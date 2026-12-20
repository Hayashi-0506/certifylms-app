<?php

declare(strict_types=1);

namespace App\Services\Stripe;

/**
 * Stripe API への窓口。driver(config('services.stripe.driver'))で実際の Stripe / fake を切り替える。
 *
 * Webhook の署名検証は API 通信を伴わないため、ここには含めず StripeWebhookVerifier が受け持つ。
 */
interface StripeGateway
{
    /**
     * 決済画面(Stripe Checkout)のセッションを作る。
     *
     * @param string $paymentId 本アプリの Payment ID(client_reference_id / metadata / 冪等キーに使う)
     * @param string $productName 決済画面に出す商品名
     * @param int $amount 金額(円)
     * @param string $customerEmail 決済画面にあらかじめ入れるメールアドレス
     * @param string $successUrl 決済完了後の戻り先。{CHECKOUT_SESSION_ID} を含める
     * @param string $cancelUrl 決済をやめたときの戻り先
     * @param int $expiresAt セッションの有効期限(UNIX 秒)
     *
     * @throws StripeException
     */
    public function createCheckoutSession(
        string $paymentId,
        string $productName,
        int $amount,
        string $customerEmail,
        string $successUrl,
        string $cancelUrl,
        int $expiresAt,
    ): StripeCheckoutSession;

    /**
     * Checkout Session の最新状態を取得する。
     *
     * @throws StripeException
     */
    public function retrieveCheckoutSession(string $sessionId): StripeCheckoutSession;
}
