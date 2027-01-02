<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Stripe;

use App\Services\Stripe\StripeApiGateway;
use App\Services\Stripe\StripeException;
use PHPUnit\Framework\Attributes\Group;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Stripe API(Checkout Session の作成)とのやり取りを、stripe-php の HTTP クライアントを差し替えて検証する。
 */
#[Group('external-api')]
class StripeApiGatewayTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: array<int, string>, params: array<string, mixed>}> */
    private array $requests = [];

    /** @var array{0: string, 1: int} */
    private array $nextResponse;

    private ?ApiConnectionException $connectionFailure = null;

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private readonly StripeApiGatewayTest $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return $this->test->record($method, $absUrl, $headers, $params);
            }
        });
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    public function record(string $method, string $url, array $headers, array $params): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'params');
        if ($this->connectionFailure !== null) {
            throw $this->connectionFailure;
        }

        return [$this->nextResponse[0], $this->nextResponse[1], ['request-id' => 'req_test']];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body, int $status = 200): void
    {
        $this->nextResponse = [json_encode($body, JSON_THROW_ON_ERROR), $status];
    }

    public function test_create_checkout_session_sends_one_time_jpy_payment(): void
    {
        $this->respond([
            'id' => 'cs_test_abc',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_abc',
            'status' => 'open',
            'payment_status' => 'unpaid',
            'amount_total' => 12000,
            'currency' => 'jpy',
            'client_reference_id' => '01JPAYMENT',
            'payment_intent' => null,
        ]);

        $session = (new StripeApiGateway('sk_test_123'))->createCheckoutSession(
            paymentId: '01JPAYMENT',
            productName: '5 回パック(追加面談 5 回)',
            amount: 12000,
            customerEmail: 'student@example.com',
            successUrl: 'http://localhost/meeting-quota/success?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'http://localhost/dashboard',
            expiresAt: 1800000000,
        );

        $this->assertSame('cs_test_abc', $session->id);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_abc', $session->url);
        $this->assertSame(12000, $session->amountTotal);

        $request = $this->requests[0];
        $this->assertSame('post', $request['method']);
        $this->assertSame('https://api.stripe.com/v1/checkout/sessions', $request['url']);
        $this->assertContains('Authorization: Bearer sk_test_123', $request['headers']);
        $this->assertContains('Idempotency-Key: checkout-01JPAYMENT', $request['headers']);

        $params = $request['params'];
        $this->assertSame('payment', $params['mode']);
        $this->assertSame(['card'], $params['payment_method_types']);
        $this->assertSame([[
            'quantity' => 1,
            'price_data' => [
                'currency' => 'jpy',
                'unit_amount' => 12000,
                'product_data' => ['name' => '5 回パック(追加面談 5 回)'],
            ],
        ]], $params['line_items']);
        $this->assertSame('01JPAYMENT', $params['client_reference_id']);
        $this->assertSame(['payment_id' => '01JPAYMENT'], $params['metadata']);
        // カードの拒否(payment_intent.payment_failed)の通知で購入記録を探すための ID
        $this->assertSame(['metadata' => ['payment_id' => '01JPAYMENT']], $params['payment_intent_data']);
        $this->assertSame('student@example.com', $params['customer_email']);
        $this->assertSame('http://localhost/meeting-quota/success?session_id={CHECKOUT_SESSION_ID}', $params['success_url']);
        $this->assertSame('http://localhost/dashboard', $params['cancel_url']);
        $this->assertSame(1800000000, $params['expires_at']);
    }

    public function test_stripe_error_is_wrapped(): void
    {
        $this->respond(['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided']], 401);

        $this->expectException(StripeException::class);
        $this->expectExceptionMessage('Invalid API Key provided');

        (new StripeApiGateway('sk_test_bad'))->createCheckoutSession('01JPAYMENT', '1 回パック', 3000, 'student@example.com', 'http://localhost/s', 'http://localhost/c', 1800000000);
    }

    public function test_connection_failure_is_wrapped(): void
    {
        $this->connectionFailure = new ApiConnectionException('Could not connect to Stripe');

        $this->expectException(StripeException::class);
        $this->expectExceptionMessage('Could not connect to Stripe');

        (new StripeApiGateway('sk_test_123'))->createCheckoutSession('01JPAYMENT', '1 回パック', 3000, 'student@example.com', 'http://localhost/s', 'http://localhost/c', 1800000000);
    }

    public function test_missing_secret_key_fails_without_calling_stripe(): void
    {
        try {
            (new StripeApiGateway(null))->createCheckoutSession('01JPAYMENT', '1 回パック', 3000, 'student@example.com', 'http://localhost/s', 'http://localhost/c', 1800000000);
            $this->fail('StripeException was not thrown.');
        } catch (StripeException $e) {
            $this->assertSame('STRIPE_SECRET が設定されていません。', $e->getMessage());
        }

        $this->assertSame([], $this->requests);
    }
}
