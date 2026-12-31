<?php

declare(strict_types=1);

namespace Tests\Unit\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use Carbon\Carbon;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Google API との HTTP のやり取りを Guzzle の MockHandler で再現して、GoogleApiCalendarClient を確かめる。
 */
class GoogleApiCalendarClientTest extends TestCase
{
    use RefreshDatabase;

    private MockHandler $mock;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    private GoogleApiCalendarClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler;
        // Google クライアントが足す認証ヘッダーも含めて記録するため、一番内側(送信直前)で記録する
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) {
            $this->history[] = ['request' => $request];

            return ($this->mock)($request, $options);
        });

        $this->client = new GoogleApiCalendarClient(
            clientId: 'test-client-id',
            clientSecret: 'test-client-secret',
            redirectUri: 'http://localhost/settings/google-calendar/callback',
            timeout: 5,
            handler: $stack,
        );
    }

    private function googleResponse(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_authorization_url_requests_offline_access_with_minimum_scopes(): void
    {
        $url = $this->client->authorizationUrl('state-123');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        $this->assertSame('state-123', $query['state']);
        $this->assertSame('test-client-id', $query['client_id']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(
            ['openid', 'email', 'https://www.googleapis.com/auth/calendar.events', 'https://www.googleapis.com/auth/calendar.freebusy'],
            explode(' ', $query['scope']),
        );
    }

    public function test_exchange_code_rejects_google_error(): void
    {
        $this->mock->append($this->googleResponse(['error' => 'invalid_grant'], 400));

        $this->expectException(GoogleCalendarException::class);
        $this->client->exchangeCode('bad-code');
    }

    public function test_exchange_code_rejects_when_calendar_scope_not_granted(): void
    {
        // 同意画面でカレンダーの権限のチェックを外された
        $this->mock->append($this->googleResponse([
            'access_token' => 'at',
            'refresh_token' => 'rt',
            'expires_in' => 3599,
            'id_token' => 'x.y.z',
            'scope' => 'openid email https://www.googleapis.com/auth/calendar.freebusy',
        ]));

        $this->expectException(GoogleCalendarException::class);
        $this->expectExceptionMessage('calendar.events');
        $this->client->exchangeCode('code');
    }

    public function test_exchange_code_rejects_invalid_id_token(): void
    {
        $this->mock->append($this->googleResponse([
            'access_token' => 'at',
            'refresh_token' => 'rt',
            'expires_in' => 3599,
            'id_token' => 'not-a-jwt',
            'scope' => 'openid email https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy',
        ]));

        $this->expectException(GoogleCalendarException::class);
        $this->client->exchangeCode('code');
    }

    public function test_exchange_code_throws_400_when_refresh_token_is_missing(): void
    {
        $this->mock->append($this->googleResponse([
            'access_token' => 'at',
            'expires_in' => 3599,
            'id_token' => 'x.y.z',
            'scope' => 'openid email https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy',
        ]));

        try {
            $this->client->exchangeCode('code');
            $this->fail('GoogleOAuthException が投げられるはず');
        } catch (GoogleOAuthException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }
    }

    public function test_busy_intervals_parses_freebusy_response(): void
    {
        $credential = GoogleCalendarCredential::factory()->create(['access_token' => 'valid-token']);
        $this->mock->append($this->googleResponse([
            'calendars' => ['primary' => ['busy' => [
                ['start' => '2026-12-21T01:00:00Z', 'end' => '2026-12-21T02:30:00Z'],
            ]]],
        ]));

        $intervals = $this->client->busyIntervals(
            $credential,
            Carbon::parse('2026-12-21 00:00'),
            Carbon::parse('2026-12-22 00:00'),
        );

        $this->assertCount(1, $intervals);
        $this->assertSame('2026-12-21 10:00', $intervals[0]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-12-21 11:30', $intervals[0]['end']->format('Y-m-d H:i'));

        $request = $this->history[0]['request'];
        $this->assertStringEndsWith('/calendar/v3/freeBusy', $request->getUri()->getPath());
        $this->assertSame('Bearer valid-token', $request->getHeaderLine('Authorization'));
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame([['id' => 'primary']], $body['items']);
    }

    public function test_busy_intervals_throws_when_calendar_has_errors(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse([
            'calendars' => ['primary' => ['errors' => [['domain' => 'global', 'reason' => 'backendError']]]],
        ]));

        $this->expectException(GoogleCalendarException::class);
        $this->client->busyIntervals($credential, Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22'));
    }

    public function test_expired_access_token_is_refreshed_and_saved(): void
    {
        $credential = GoogleCalendarCredential::factory()->expired()->create([
            'access_token' => 'old-token',
            'refresh_token' => 'refresh-token',
        ]);
        $this->mock->append(
            $this->googleResponse(['access_token' => 'new-token', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            $this->googleResponse(['calendars' => ['primary' => ['busy' => []]]]),
        );

        $this->client->busyIntervals($credential, Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22'));

        $this->assertStringContainsString('oauth2.googleapis.com/token', (string) $this->history[0]['request']->getUri());
        $this->assertSame('Bearer new-token', $this->history[1]['request']->getHeaderLine('Authorization'));
        $fresh = $credential->fresh();
        $this->assertSame('new-token', $fresh->access_token);
        $this->assertSame('refresh-token', $fresh->refresh_token);
        $this->assertTrue($fresh->token_expires_at->greaterThan(now()->addMinutes(50)));
    }

    public function test_refresh_failure_throws_and_keeps_credential(): void
    {
        // コーチが Google 側で許可を取り消した等
        $credential = GoogleCalendarCredential::factory()->expired()->create(['access_token' => 'old-token']);
        $this->mock->append($this->googleResponse(['error' => 'invalid_grant'], 400));

        try {
            $this->client->busyIntervals($credential, Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22'));
            $this->fail('GoogleCalendarException が投げられるはず');
        } catch (GoogleCalendarException) {
            $this->assertSame('old-token', $credential->fresh()->access_token);
        }
    }

    private function unauthorized(): Response
    {
        return $this->googleResponse(['error' => ['code' => 401, 'message' => 'Invalid Credentials']], 401);
    }

    public function test_api_is_retried_once_after_refresh_when_google_returns_401(): void
    {
        // 保存済みの期限は残っているが、Google 側では失効している
        $credential = GoogleCalendarCredential::factory()->create([
            'access_token' => 'old-token',
            'refresh_token' => 'refresh-token',
        ]);
        $this->mock->append(
            $this->unauthorized(),
            $this->googleResponse(['access_token' => 'new-token', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            new Response(204),
        );

        $this->client->deleteEvent($credential, 'evt');

        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer old-token', $this->history[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringContainsString('oauth2.googleapis.com/token', (string) $this->history[1]['request']->getUri());
        $this->assertSame('DELETE', $this->history[2]['request']->getMethod());
        $this->assertSame('Bearer new-token', $this->history[2]['request']->getHeaderLine('Authorization'));
        $this->assertSame('new-token', $credential->fresh()->access_token);
    }

    public function test_api_is_not_retried_when_refresh_after_401_fails(): void
    {
        $credential = GoogleCalendarCredential::factory()->create(['access_token' => 'old-token']);
        $this->mock->append($this->unauthorized(), $this->googleResponse(['error' => 'invalid_grant'], 400));

        try {
            $this->client->deleteEvent($credential, 'evt');
            $this->fail('GoogleCalendarException が投げられるはず');
        } catch (GoogleCalendarException) {
            $this->assertCount(2, $this->history);
            $this->assertSame('old-token', $credential->fresh()->access_token);
        }
    }

    public function test_api_is_retried_only_once(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append(
            $this->unauthorized(),
            $this->googleResponse(['access_token' => 'new-token', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            $this->unauthorized(),
        );

        try {
            $this->client->deleteEvent($credential, 'evt');
            $this->fail('GoogleCalendarException が投げられるはず');
        } catch (GoogleCalendarException) {
            $this->assertCount(3, $this->history);
        }
    }

    public function test_insert_event_returns_event_id(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse(['id' => 'evt123']));

        $eventId = $this->client->insertEvent($credential, new GoogleCalendarEvent(
            summary: '面談',
            description: '相談内容',
            start: Carbon::parse('2026-12-21 10:00'),
            end: Carbon::parse('2026-12-21 11:00'),
            location: 'https://meet.example.com/room',
        ));

        $this->assertSame('evt123', $eventId);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/calendars/primary/events', $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('面談', $body['summary']);
        $this->assertSame('2026-12-21T10:00:00+09:00', $body['start']['dateTime']);
        $this->assertSame('Asia/Tokyo', $body['start']['timeZone']);
        $this->assertSame('https://meet.example.com/room', $body['location']);
    }

    public function test_delete_event_treats_already_deleted_as_success(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append(
            $this->googleResponse(['error' => ['code' => 410, 'message' => 'Resource has been deleted']], 410),
            $this->googleResponse(['error' => ['code' => 404, 'message' => 'Not Found']], 404),
        );

        $this->client->deleteEvent($credential, 'evt-gone');
        $this->client->deleteEvent($credential, 'evt-missing');

        $this->assertSame('DELETE', $this->history[0]['request']->getMethod());
        $this->assertStringEndsWith('/calendars/primary/events/evt-gone', $this->history[0]['request']->getUri()->getPath());
    }

    public function test_delete_event_throws_on_server_error(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse(['error' => ['code' => 500, 'message' => 'Backend Error']], 500));

        $this->expectException(GoogleCalendarException::class);
        $this->client->deleteEvent($credential, 'evt');
    }
}
