<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use App\Models\Payment;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * 実際の Stripe API を呼ぶ StripeGateway。
 *
 * 決済画面は Stripe がホストする Checkout に任せる(カード情報は本アプリを通らない)。
 * 価格は面談パックの値から都度 price_data で渡し、通貨は円・都度購入(mode = payment)に固定する。
 */
final class StripeApiGateway implements StripeGateway
{
    private ?StripeClient $client = null;

    public function __construct(
        private readonly ?string $secretKey,
    ) {}

    public function createCheckoutSession(
        string $paymentId,
        string $productName,
        int $amount,
        string $customerEmail,
        string $successUrl,
        string $cancelUrl,
        int $expiresAt,
    ): StripeCheckoutSession {
        try {
            $session = $this->client()->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => Payment::CURRENCY,
                        'unit_amount' => $amount,
                        'product_data' => ['name' => $productName],
                    ],
                ]],
                'client_reference_id' => $paymentId,
                'metadata' => ['payment_id' => $paymentId],
                'payment_intent_data' => ['metadata' => ['payment_id' => $paymentId]],
                'customer_email' => $customerEmail,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'expires_at' => $expiresAt,
                'locale' => 'ja',
            ], ['idempotency_key' => 'checkout-'.$paymentId]);
        } catch (ApiErrorException $e) {
            throw new StripeException('Stripe の決済画面を作成できませんでした: '.$e->getMessage(), previous: $e);
        }

        return StripeCheckoutSession::fromArray($session->toArray());
    }

    public function retrieveCheckoutSession(string $sessionId): StripeCheckoutSession
    {
        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException $e) {
            throw new StripeException('Stripe の決済状態を取得できませんでした: '.$e->getMessage(), previous: $e);
        }

        return StripeCheckoutSession::fromArray($session->toArray());
    }

    private function client(): StripeClient
    {
        if ($this->secretKey === null || $this->secretKey === '') {
            throw new StripeException('STRIPE_SECRET が設定されていません。');
        }

        return $this->client ??= new StripeClient($this->secretKey);
    }
}
