<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use App\Models\Payment;
use Illuminate\Support\Str;

/**
 * Stripe に接続しない StripeGateway(ローカル確認・テスト用)。
 *
 * 決済画面へは進まず、そのまま決済完了の戻り先(success_url)へ移動する。
 * 通知(Webhook)は届かないので、購入は「決済待ち」のまま。加算まで試すときは、README の手順で署名つきの通知を送る。
 * テストでは $failCreate で失敗を再現する。
 */
final class FakeStripeGateway implements StripeGateway
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    public bool $failCreate = false;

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
}
