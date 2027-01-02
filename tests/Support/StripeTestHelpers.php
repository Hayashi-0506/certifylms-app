<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\Stripe\FakeStripeGateway;
use App\Services\Stripe\StripeGateway;
use Illuminate\Testing\TestResponse;

/**
 * 追加面談購入(S-A-03)のテスト用ヘルパ。
 */
trait StripeTestHelpers
{
    protected FakeStripeGateway $stripe;

    protected function useFakeStripe(): FakeStripeGateway
    {
        $this->stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $this->stripe);

        return $this->stripe;
    }

    protected function learningStudent(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    protected function publishedPack(int $count = 5, int $price = 12000, string $name = '5 回パック'): MeetingPack
    {
        return MeetingPack::factory()->published()->withCount($count)->withPrice($price)->create(['name' => $name]);
    }

    protected function remaining(User $user): int
    {
        return app(MeetingQuotaService::class)->remaining($user->refresh());
    }

    /**
     * Stripe-Signature ヘッダの値を、Stripe と同じ形式(HMAC-SHA256)で作る。
     */
    protected function stripeSignature(string $payload, ?string $secret = 'whsec_test_secret', ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", (string) $secret);
    }

    /**
     * 正しく署名した通知(Webhook)を送る。シークレットとタイムスタンプは差し替えられる。
     *
     * @param array<string, mixed> $event
     */
    protected function postStripeWebhook(array $event, ?string $secret = 'whsec_test_secret', ?int $timestamp = null): TestResponse
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        return $this->postRawStripeWebhook($payload, $this->stripeSignature($payload, $secret, $timestamp));
    }

    /**
     * 本文と署名をそのまま送る(不正な署名・署名の欠落の再現用)。$signature が null なら署名ヘッダを付けない。
     */
    protected function postRawStripeWebhook(string $payload, ?string $signature): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) {
            $server['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return $this->call('POST', route('webhooks.stripe'), [], [], [], $server, $payload);
    }

    /**
     * Checkout Session のイベントを組み立てる。既定は Payment どおりの「支払い済み」。
     *
     * @param array<string, mixed> $overrides data.object を上書きする値
     *
     * @return array<string, mixed>
     */
    protected function checkoutSessionEvent(Payment $payment, string $type = 'checkout.session.completed', array $overrides = [], ?string $eventId = null): array
    {
        return [
            'id' => $eventId ?? 'evt_test_'.bin2hex(random_bytes(8)),
            'object' => 'event',
            'type' => $type,
            'created' => time(),
            'data' => [
                'object' => $overrides + [
                    'id' => $payment->stripe_checkout_session_id,
                    'object' => 'checkout.session',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'amount_total' => $payment->amount,
                    'currency' => 'jpy',
                    'client_reference_id' => $payment->id,
                    'payment_intent' => 'pi_test_'.$payment->id,
                    'metadata' => ['payment_id' => $payment->id],
                ],
            ],
        ];
    }

    /**
     * カードの拒否(payment_intent.payment_failed)のイベントを組み立てる。Checkout Session の ID は含まれない。
     *
     * @return array<string, mixed>
     */
    protected function paymentFailedEvent(Payment $payment): array
    {
        return [
            'id' => 'evt_test_'.bin2hex(random_bytes(8)),
            'object' => 'event',
            'type' => 'payment_intent.payment_failed',
            'created' => time(),
            'data' => [
                'object' => [
                    'id' => 'pi_test_'.$payment->id,
                    'object' => 'payment_intent',
                    'status' => 'requires_payment_method',
                    'amount' => $payment->amount,
                    'currency' => 'jpy',
                    'metadata' => ['payment_id' => $payment->id],
                ],
            ],
        ];
    }
}
