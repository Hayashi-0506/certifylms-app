<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\GoogleCalendarCredential;
use App\Services\AiChat\AiChatLlmClient;
use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\Stripe\StripeGateway;
use Closure;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Throwable;

/**
 * モックし忘れた外部 API への通信が、3 連携のどれでもテストの失敗になることを確かめる。
 * 本番と同じ driver に切り替えて、モックなしで呼び出す。
 */
#[Group('external-api')]
class PreventsExternalRequestsTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: Closure(): mixed, 2: string}>
     */
    public static function unmockedCalls(): array
    {
        return [
            'Gemini' => [
                ['ai-chat.driver' => 'gemini', 'ai-chat.gemini.api_key' => 'test-key'],
                fn () => app(AiChatLlmClient::class)->generate('', [['role' => 'user', 'text' => '質問']]),
                'https://generativelanguage.googleapis.com/',
            ],
            'Google カレンダー(API)' => [
                ['services.google_calendar.driver' => 'google'],
                fn () => app(GoogleCalendarClient::class)->deleteEvent(self::credential(), 'evt'),
                'https://www.googleapis.com/calendar/',
            ],
            'Google カレンダー(認可コードの引き換え)' => [
                ['services.google_calendar.driver' => 'google'],
                fn () => app(GoogleCalendarClient::class)->exchangeCode('code'),
                'https://oauth2.googleapis.com/token',
            ],
            'Stripe' => [
                ['services.stripe.driver' => 'stripe', 'services.stripe.secret' => 'sk_test_123'],
                fn () => app(StripeGateway::class)->createCheckoutSession('01JPAYMENT', '1 回パック', 3000, 'student@example.com', 'http://localhost/s', 'http://localhost/c', 1800000000),
                'https://api.stripe.com/v1/checkout/sessions',
            ],
        ];
    }

    private static function credential(): GoogleCalendarCredential
    {
        return new GoogleCalendarCredential([
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('unmockedCalls')]
    public function test_unmocked_request_fails_the_test_even_if_the_exception_is_swallowed(array $config, Closure $call, string $url): void
    {
        config($config);

        try {
            $call();
        } catch (Throwable) {
            // 面談機能のように、呼び出し側が例外を握りつぶした場合を再現する
        }

        $message = null;
        try {
            $this->assertNoStrayExternalRequests();
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }
        // このテスト自身が、終了時の検査で失敗しないようにする
        $this->strayExternalRequests = [];

        $this->assertNotNull($message, '通信が検知されなかった');
        $this->assertStringContainsString($url, $message);
    }

    public function test_mocked_request_is_not_reported(): void
    {
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('https://generativelanguage.googleapis.com/v1beta/models')->json('ok'));
        $this->assertSame([], $this->strayExternalRequests);
    }

    public function test_https_requests_outside_the_guards_are_sent_to_nonexistent_proxy(): void
    {
        // テストの中で GoogleApiCalendarClient をハンドラなしで直接作るなど、見張りを通らない通信も外に出さない
        $proxy = (new GuzzleClient)->getConfig('proxy');

        $this->assertSame('http://127.0.0.1:9', $proxy['https']);
        $this->assertSame(['localhost', '127.0.0.1'], $proxy['no']);
        // curl は小文字の環境変数を見る(Stripe)
        $this->assertSame('http://127.0.0.1:9', getenv('https_proxy'));
        $this->assertSame('localhost,127.0.0.1', getenv('no_proxy'));
    }

    public function test_default_drivers_in_tests_do_not_use_external_apis(): void
    {
        $this->assertSame('fake', config('ai-chat.driver'));
        $this->assertSame('fake', config('services.google_calendar.driver'));
        $this->assertSame('fake', config('services.stripe.driver'));
        $this->assertNotInstanceOf(GoogleApiCalendarClient::class, app(GoogleCalendarClient::class));
    }
}
