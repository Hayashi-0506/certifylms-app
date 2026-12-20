<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use App\Models\Payment;
use Illuminate\Support\Str;

/**
 * Stripe に接続しない StripeGateway(ローカル確認・テスト用)。
 *
 * 決済画面へは進まず、そのまま決済完了の戻り先(success_url)へ移動する。
 * 戻り先で状態を取得すると「支払い済み」を返すので、Stripe のアカウントがなくても購入から残数加算までを試せる。
 * テストでは $failCreate / $sessionOverrides で失敗や未払いを再現する。
 */
final class FakeStripeGateway implements StripeGateway
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    /** @var list<string> */
    public array $retrieved = [];

    public bool $failCreate = false;

    public bool $failRetrieve = false;

    /** @var array<string, array<string, mixed>> セッション ID ごとに retrieve の戻り値を上書きする */
    public array $sessionOverrides = [];

    public function createCheckoutSession(
        string $paymentId,
        string $productName,
        int $amount,
        string $customerEmail,
        string $successUrl,
        string $cancelUrl,
        int $expiresAt,
    ): StripeCheckoutSession {
        if ($this->failCreate) {
            throw new StripeException('fake: 決済画面を作成できませんでした。');
        }

        $sessionId = 'cs_test_fake_'.Str::lower((string) Str::ulid());

        $this->created[] = compact('paymentId', 'productName', 'amount', 'customerEmail', 'successUrl', 'cancelUrl', 'expiresAt') + ['sessionId' => $sessionId];

        return new StripeCheckoutSession(
            id: $sessionId,
            url: str_replace('{CHECKOUT_SESSION_ID}', $sessionId, $successUrl),
            status: 'open',
            paymentStatus: 'unpaid',
            amountTotal: $amount,
            currency: Payment::CURRENCY,
            paymentIntentId: null,
            clientReferenceId: $paymentId,
        );
    }

    public function retrieveCheckoutSession(string $sessionId): StripeCheckoutSession
    {
        $this->retrieved[] = $sessionId;

        if ($this->failRetrieve) {
            throw new StripeException('fake: 決済状態を取得できませんでした。');
        }

        $payment = Payment::query()->where('stripe_checkout_session_id', $sessionId)->first();

        return StripeCheckoutSession::fromArray(($this->sessionOverrides[$sessionId] ?? []) + [
            'id' => $sessionId,
            'status' => 'complete',
            'payment_status' => 'paid',
            'amount_total' => $payment?->amount,
            'currency' => Payment::CURRENCY,
            'payment_intent' => 'pi_test_fake_'.substr($sessionId, -10),
            'client_reference_id' => $payment?->id,
        ]);
    }
}
