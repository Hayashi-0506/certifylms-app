<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Models\Payment;
use App\Services\Stripe\StripeCheckoutSession;
use Illuminate\Support\Facades\Log;

/**
 * 署名検証済みの Stripe イベントを処理するユースケース。受け付けるイベントは次の 3 つ。
 *
 * | イベント | 処理 |
 * |---|---|
 * | checkout.session.completed(支払い済み) | 購入を完了にして残面談回数を加算 |
 * | checkout.session.expired | 決済待ちの購入を失敗にする(残数は変えない) |
 * | payment_intent.payment_failed | 同上 |
 * | 上記以外 / 本アプリが作っていない決済 | 何もしない |
 *
 * 同じイベントの再送や順序の入れ替わりは、購入の状態で吸収する(完了は 1 回だけ、失敗にするのは決済待ちのときだけ)。
 */
final class HandleStripeWebhookAction
{
    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    public function __construct(
        private readonly CompletePaymentAction $completePayment,
        private readonly FailPaymentAction $failPayment,
    ) {}

    /**
     * @param array{id: string, type: string, object: array<string, mixed>} $event
     *
     * @return self::PROCESSED|self::IGNORED
     */
    public function __invoke(array $event): string
    {
        $changed = match ($event['type']) {
            'checkout.session.completed' => ($this->completePayment)(StripeCheckoutSession::fromArray($event['object'])),
            'checkout.session.expired' => $this->fail($event, 'stripe_checkout_session_id', $event['object']['id'] ?? null),
            // PaymentIntent のイベントには Checkout Session の ID がないので、決済画面を作るときに渡した購入記録の ID で探す
            'payment_intent.payment_failed' => $this->fail($event, 'id', $event['object']['metadata']['payment_id'] ?? null),
            default => false,
        };

        return $changed ? self::PROCESSED : self::IGNORED;
    }

    /**
     * @param array{id: string, type: string, object: array<string, mixed>} $event
     */
    private function fail(array $event, string $column, mixed $value): bool
    {
        $payment = is_string($value) ? Payment::query()->where($column, $value)->first() : null;

        if ($payment === null) {
            Log::channel('stripe')->warning('本アプリの購入記録にない決済の通知を受け取りました。', [
                'event_id' => $event['id'],
                'type' => $event['type'],
                'object_id' => $event['object']['id'] ?? null,
            ]);

            return false;
        }

        return ($this->failPayment)($payment);
    }
}
