<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use Closure;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * モックしていない外部 API への通信を、送信の直前で止めてテストを失敗させる仕組み(T-A-04)。全テストで有効。
 *
 * 3 つの連携は HTTP の送り方が違うため、それぞれの送信口に見張りを置く。
 *
 * | 連携 | 送り方 | 見張りの置き場所 |
 * |---|---|---|
 * | Gemini | Laravel の Http ファサード | Http::preventStrayRequests() |
 * | Google カレンダー | google/apiclient(内部は Guzzle) | コンテナが返す GoogleApiCalendarClient の Guzzle ハンドラ |
 * | Stripe | stripe-php 独自の HTTP クライアント | ApiRequestor::setHttpClient() |
 *
 * 面談機能は Google の障害を握りつぶして続行するので、例外を投げるだけではテストが通ってしまう。
 * そのため止めた通信を記録しておき、テストの最後に 1 件でもあれば失敗させる。
 */
trait PreventsExternalRequests
{
    /** @var list<string> 止めた通信("POST https://...") */
    protected array $strayExternalRequests = [];

    protected function preventExternalRequests(): void
    {
        $this->guardHttpFacade();
        $this->guardGoogleClient();
        $this->guardStripeClient();
    }

    protected function assertNoStrayExternalRequests(): void
    {
        if ($this->strayExternalRequests !== []) {
            $this->fail("モックしていない外部 API への通信が発生しました:\n- ".implode("\n- ", $this->strayExternalRequests));
        }
    }

    private function guardHttpFacade(): void
    {
        Http::preventStrayRequests();
        Http::globalMiddleware(fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler) {
            try {
                return $handler($request, $options);
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), 'without a matching fake')) {
                    $this->strayExternalRequests[] = $request->getMethod().' '.$request->getUri();
                }

                throw $e;
            }
        });
    }

    private function guardGoogleClient(): void
    {
        $this->app->extend(GoogleCalendarClient::class, fn (GoogleCalendarClient $client) => $client instanceof GoogleApiCalendarClient
            ? new GoogleApiCalendarClient(
                clientId: 'test-client-id',
                clientSecret: 'test-client-secret',
                redirectUri: 'http://localhost/settings/google-calendar/callback',
                timeout: 1,
                handler: HandlerStack::create(fn (RequestInterface $request) => $this->blockExternalRequest($request->getMethod(), (string) $request->getUri())),
            )
            : $client);
    }

    private function guardStripeClient(): void
    {
        ApiRequestor::setHttpClient(new class($this->blockExternalRequest(...)) implements ClientInterface
        {
            public function __construct(private readonly Closure $block) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                ($this->block)(strtoupper($method), $absUrl);
            }
        });
    }

    private function blockExternalRequest(string $method, string $url): never
    {
        $this->strayExternalRequests[] = $method.' '.$url;

        throw new RuntimeException("モックしていない外部 API への通信を止めました: {$method} {$url}");
    }
}
