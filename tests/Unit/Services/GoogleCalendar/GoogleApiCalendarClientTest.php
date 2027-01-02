<?php

declare(strict_types=1);

namespace Tests\Unit\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use Carbon\Carbon;
use Closure;
use Firebase\JWT\JWT;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Google API との HTTP のやり取りを Guzzle の MockHandler で再現して、GoogleApiCalendarClient を確かめる。
 */
#[Group('external-api')]
class GoogleApiCalendarClientTest extends TestCase
{
    use RefreshDatabase;

    private MockHandler $mock;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    private GoogleApiCalendarClient $client;

    /** ID トークンの署名に使うテスト用の秘密鍵(生成に時間がかかるため使い回す) */
    private static ?OpenSSLAsymmetricKey $signingKey = null;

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

    private function connectionFailure(): ConnectException
    {
        return new ConnectException('cURL error 28: Operation timed out', new Request('GET', 'https://www.googleapis.com'));
    }

    private static function signingKey(): OpenSSLAsymmetricKey
    {
        return self::$signingKey ??= openssl_pkey_new(['private_key_bits' => 2048]);
    }

    /**
     * Google が発行したものと同じ形式の ID トークンを作る。
     *
     * @param array<string, mixed> $claims
     */
    private static function idToken(array $claims = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        return JWT::encode(array_filter([
            'iss' => 'https://accounts.google.com',
            'aud' => 'test-client-id',
            'sub' => '1234567890',
            'email' => 'coach@gmail.example',
            'email_verified' => true,
            'iat' => time(),
            'exp' => time() + 3600,
            ...$claims,
        ], fn ($claim) => $claim !== null), $key ?? self::signingKey(), 'RS256', 'test-kid');
    }

    /**
     * Google が公開している、ID トークンの検証用の公開鍵の一覧。
     */
    private function googlePublicKeys(): Response
    {
        $rsa = openssl_pkey_get_details(self::signingKey())['rsa'];
        $encode = fn (string $value) => JWT::urlsafeB64Encode($value);

        return $this->googleResponse(['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => 'test-kid',
            'n' => $encode($rsa['n']),
            'e' => $encode($rsa['e']),
        ]]]);
    }

    /**
     * @param array<string, mixed> $overrides null の項目は応答から除く
     */
    private function tokenResponse(array $overrides = []): Response
    {
        return $this->googleResponse(array_filter([
            'access_token' => 'at',
            'refresh_token' => 'rt',
            'expires_in' => 3599,
            'scope' => 'openid email https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy',
            'token_type' => 'Bearer',
            'id_token' => self::idToken(),
            ...$overrides,
        ], fn ($value) => $value !== null));
    }

    public function test_exchange_code_returns_token_of_verified_google_account(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->mock->append($this->tokenResponse(), $this->googlePublicKeys());

        $token = $this->client->exchangeCode('auth-code');

        $this->assertSame('coach@gmail.example', $token->calendarId);
        $this->assertSame('at', $token->accessToken);
        $this->assertSame('rt', $token->refreshToken);
        $this->assertTrue($token->expiresAt->equalTo(now()->addSeconds(3599)));

        $request = $this->history[0]['request'];
        $this->assertSame('https://oauth2.googleapis.com/token', (string) $request->getUri());
        parse_str((string) $request->getBody(), $body);
        $this->assertSame('authorization_code', $body['grant_type']);
        $this->assertSame('auth-code', $body['code']);
        $this->assertSame('test-client-id', $body['client_id']);
        $this->assertSame('http://localhost/settings/google-calendar/callback', $body['redirect_uri']);
    }

    /**
     * @return array<string, array{0: Closure(): string}>
     */
    public static function untrustedIdTokens(): array
    {
        return [
            '別のアプリ宛て' => [fn () => self::idToken(['aud' => 'other-client-id'])],
            '発行者が Google ではない' => [fn () => self::idToken(['iss' => 'https://evil.example.com'])],
            '有効期限切れ' => [fn () => self::idToken(['iat' => time() - 7200, 'exp' => time() - 3600])],
            '署名した鍵が Google のものではない' => [fn () => self::idToken(key: openssl_pkey_new(['private_key_bits' => 2048]))],
            'メールアドレスが未確認' => [fn () => self::idToken(['email_verified' => false])],
            'メールアドレスなし' => [fn () => self::idToken(['email' => null])],
        ];
    }

    #[DataProvider('untrustedIdTokens')]
    public function test_exchange_code_rejects_untrusted_id_token(Closure $idToken): void
    {
        $this->mock->append($this->tokenResponse(['id_token' => $idToken()]), $this->googlePublicKeys());

        $this->expectException(GoogleCalendarException::class);
        $this->expectExceptionMessage('Google の ID トークンが不正です。');
        $this->client->exchangeCode('code');
    }

    public function test_exchange_code_fails_when_google_public_keys_are_unavailable(): void
    {
        $this->mock->append($this->tokenResponse(), $this->connectionFailure());

        $this->expectException(GoogleCalendarException::class);
        $this->expectExceptionMessage('Google の ID トークンを検証できませんでした。');
        $this->client->exchangeCode('code');
    }

    public function test_exchange_code_rejects_response_without_id_token(): void
    {
        $this->mock->append($this->tokenResponse(['id_token' => null]));

        $this->expectException(GoogleCalendarException::class);
        $this->expectExceptionMessage('Google から ID トークンが返されませんでした。');
        $this->client->exchangeCode('code');
    }

    public function test_exchange_code_wraps_connection_failure(): void
    {
        $this->mock->append($this->connectionFailure());

        $this->expectException(GoogleCalendarException::class);
        $this->client->exchangeCode('code');
    }

    public function test_revoke_sends_refresh_token(): void
    {
        $credential = GoogleCalendarCredential::factory()->create(['refresh_token' => 'refresh-token']);
        $this->mock->append($this->googleResponse([]));

        $this->client->revoke($credential);

        $request = $this->history[0]['request'];
        $this->assertSame('https://oauth2.googleapis.com/revoke', (string) $request->getUri());
        $this->assertSame('token=refresh-token', (string) $request->getBody());
    }

    public function test_revoke_throws_when_google_rejects_or_is_unreachable(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append(
            $this->googleResponse(['error' => 'invalid_token'], 400),
            $this->connectionFailure(),
        );

        foreach (['取り消し済み', '通信エラー'] as $case) {
            try {
                $this->client->revoke($credential);
                $this->fail("GoogleCalendarException が投げられるはず({$case})");
            } catch (GoogleCalendarException) {
                $this->assertModelExists($credential);
            }
        }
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

    public function test_busy_intervals_is_empty_when_calendar_has_no_events(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse(['calendars' => ['primary' => ['busy' => []]]]));

        $this->assertSame([], $this->client->busyIntervals($credential, Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22')));
    }

    public function test_busy_intervals_throws_when_response_has_no_calendar(): void
    {
        // 「予定なし」と取り違えて、空いていない時刻を空き枠にしない
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse([]));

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

    /**
     * @param array<string, mixed> $overrides
     */
    private function refreshed(array $overrides = []): Response
    {
        return $this->googleResponse(['access_token' => 'new-token', 'expires_in' => 3599, 'token_type' => 'Bearer', ...$overrides]);
    }

    private function unauthorized(): Response
    {
        return $this->googleResponse(['error' => ['code' => 401, 'message' => 'Invalid Credentials']], 401);
    }

    /**
     * カレンダー操作 3 種類。[操作, 成功したときの応答, HTTP メソッド]。
     *
     * @return array<string, array{0: Closure(GoogleApiCalendarClient, GoogleCalendarCredential): mixed, 1: array<string, mixed>, 2: string}>
     */
    public static function calendarOperations(): array
    {
        return [
            '空き時刻の取得' => [
                fn (GoogleApiCalendarClient $client, GoogleCalendarCredential $credential) => $client->busyIntervals($credential, Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22')),
                ['calendars' => ['primary' => ['busy' => []]]],
                'POST',
            ],
            '予定の作成' => [
                fn (GoogleApiCalendarClient $client, GoogleCalendarCredential $credential) => $client->insertEvent($credential, new GoogleCalendarEvent(
                    summary: '面談',
                    description: '相談内容',
                    start: Carbon::parse('2026-12-21 10:00'),
                    end: Carbon::parse('2026-12-21 11:00'),
                    location: null,
                )),
                ['id' => 'evt123'],
                'POST',
            ],
            '予定の削除' => [
                fn (GoogleApiCalendarClient $client, GoogleCalendarCredential $credential) => $client->deleteEvent($credential, 'evt'),
                [],
                'DELETE',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $success
     */
    #[DataProvider('calendarOperations')]
    public function test_api_is_retried_once_after_refresh_when_google_returns_401(Closure $operation, array $success, string $method): void
    {
        // 保存済みの期限は残っているが、Google 側では失効している
        $credential = GoogleCalendarCredential::factory()->create([
            'access_token' => 'old-token',
            'refresh_token' => 'refresh-token',
        ]);
        $this->mock->append($this->unauthorized(), $this->refreshed(), $this->googleResponse($success));

        $operation($this->client, $credential);

        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer old-token', $this->history[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringContainsString('oauth2.googleapis.com/token', (string) $this->history[1]['request']->getUri());
        $this->assertSame($method, $this->history[2]['request']->getMethod());
        $this->assertSame((string) $this->history[0]['request']->getUri(), (string) $this->history[2]['request']->getUri());
        $this->assertSame((string) $this->history[0]['request']->getBody(), (string) $this->history[2]['request']->getBody());
        $this->assertSame('Bearer new-token', $this->history[2]['request']->getHeaderLine('Authorization'));
        $this->assertSame('new-token', $credential->fresh()->access_token);
    }

    #[DataProvider('calendarOperations')]
    public function test_api_is_not_called_when_refresh_of_expired_token_fails(Closure $operation): void
    {
        $credential = GoogleCalendarCredential::factory()->expired()->create(['access_token' => 'old-token']);

        foreach ([$this->connectionFailure(), $this->googleResponse(['error' => 'invalid_grant'], 400)] as $i => $failure) {
            $this->mock->append($failure);
            try {
                $operation($this->client, $credential);
                $this->fail('GoogleCalendarException が投げられるはず');
            } catch (GoogleCalendarException) {
                // 送ったのはトークンの更新だけで、期限切れのトークンでは API を呼ばない
                $this->assertCount($i + 1, $this->history);
                $this->assertStringContainsString('oauth2.googleapis.com/token', (string) $this->history[$i]['request']->getUri());
                $this->assertSame('old-token', $credential->fresh()->access_token);
            }
        }
    }

    #[DataProvider('calendarOperations')]
    public function test_connection_failure_is_wrapped_without_refresh_or_retry(Closure $operation): void
    {
        $credential = GoogleCalendarCredential::factory()->create(['access_token' => 'valid-token']);
        $this->mock->append($this->connectionFailure());

        try {
            $operation($this->client, $credential);
            $this->fail('GoogleCalendarException が投げられるはず');
        } catch (GoogleCalendarException $e) {
            $this->assertStringContainsString('Operation timed out', (string) $e->getPrevious()?->getMessage());
            $this->assertCount(1, $this->history);
            $this->assertSame('valid-token', $credential->fresh()->access_token);
        }
    }

    public function test_token_refreshed_before_call_is_not_refreshed_again_on_401(): void
    {
        $credential = GoogleCalendarCredential::factory()->expired()->create();
        $this->mock->append($this->refreshed(), $this->unauthorized());

        try {
            $this->client->deleteEvent($credential, 'evt');
            $this->fail('GoogleCalendarException が投げられるはず');
        } catch (GoogleCalendarException) {
            $this->assertCount(2, $this->history);
        }
    }

    public function test_token_is_refreshed_when_remaining_time_is_60_seconds_or_less(): void
    {
        $this->travelTo(now()->startOfSecond());
        $valid = GoogleCalendarCredential::factory()->create(['access_token' => 'valid-token', 'token_expires_at' => now()->addSeconds(61)]);
        $expiring = GoogleCalendarCredential::factory()->create(['token_expires_at' => now()->addSeconds(60)]);

        $this->mock->append(new Response(204));
        $this->client->deleteEvent($valid, 'evt');
        $this->assertCount(1, $this->history);
        $this->assertSame('Bearer valid-token', $this->history[0]['request']->getHeaderLine('Authorization'));

        $this->mock->append($this->refreshed(), new Response(204));
        $this->client->deleteEvent($expiring, 'evt');
        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer new-token', $this->history[2]['request']->getHeaderLine('Authorization'));
    }

    public function test_rotated_refresh_token_is_saved(): void
    {
        $credential = GoogleCalendarCredential::factory()->expired()->create(['refresh_token' => 'old-refresh']);
        $this->mock->append($this->refreshed(['refresh_token' => 'new-refresh']), new Response(204));

        $this->client->deleteEvent($credential, 'evt');

        $this->assertSame('new-refresh', $credential->fresh()->refresh_token);
    }

    public function test_already_deleted_event_is_success_after_refresh_and_retry(): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append(
            $this->unauthorized(),
            $this->refreshed(),
            $this->googleResponse(['error' => ['code' => 410, 'message' => 'Resource has been deleted']], 410),
        );

        $this->client->deleteEvent($credential, 'evt-gone');

        $this->assertCount(3, $this->history);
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

    /**
     * @return array<string, array{0: int}>
     */
    public static function deleteErrors(): array
    {
        return [
            '権限なし(403)' => [403],
            'Google の障害(500)' => [500],
        ];
    }

    #[DataProvider('deleteErrors')]
    public function test_delete_event_throws_unless_already_deleted(int $status): void
    {
        $credential = GoogleCalendarCredential::factory()->create();
        $this->mock->append($this->googleResponse(['error' => ['code' => $status, 'message' => 'Error']], $status));

        $this->expectException(GoogleCalendarException::class);
        $this->client->deleteEvent($credential, 'evt');
    }
}
