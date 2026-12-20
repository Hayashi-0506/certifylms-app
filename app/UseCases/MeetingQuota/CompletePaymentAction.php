<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Services\Stripe\StripeCheckoutSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stripe で決済が完了した購入を「完了」にし、購入した回数だけ残面談回数を加算するユースケース。
 *
 * Stripe からの通知(Webhook)と、決済完了画面での状態確認の両方から呼ばれる。どちらが先に来ても、
 * 何度呼ばれても、加算は 1 回だけになるようにする。
 *
 * - Payment の行を lockForUpdate してから状態を見る。決済待ち(pending)のときだけ処理し、それ以外は何もしない
 * - Stripe 側の金額・通貨・参照 ID が購入時の控えと一致しないときは加算しない(改ざん・取り違えの防止)
 * - 加算は MeetingQuotaTransaction(type = purchased、related_payment_id 付き)を 1 件作る
 */
final class CompletePaymentAction
{
    /**
     * @return bool このとき初めて完了にして加算したら true(すでに完了済み・対象外なら false)
     */
    public function __invoke(StripeCheckoutSession $session): bool
    {
        if (! $session->isPaid()) {
            return false;
        }

        return DB::transaction(function () use ($session): bool {
            $payment = Payment::query()
                ->where('stripe_checkout_session_id', $session->id)
                ->lockForUpdate()
                ->first();

            if ($payment === null || $payment->status !== PaymentStatus::Pending) {
                return false;
            }

            if (! $this->matches($payment, $session)) {
                Log::channel('stripe')->error('決済完了の内容が購入時の控えと一致しないため、残面談回数を加算しませんでした。', [
                    'payment_id' => $payment->id,
                    'session_id' => $session->id,
                    'expected_amount' => $payment->amount,
                    'actual_amount' => $session->amountTotal,
                    'actual_currency' => $session->currency,
                    'client_reference_id' => $session->clientReferenceId,
                ]);

                return false;
            }

            $now = now();

            $payment->forceFill([
                'status' => PaymentStatus::Succeeded,
                'stripe_payment_intent_id' => $session->paymentIntentId ?? $payment->stripe_payment_intent_id,
                'paid_at' => $now,
            ])->save();

            MeetingQuotaTransaction::create([
                'user_id' => $payment->user_id,
                'type' => MeetingQuotaTransactionType::Purchased,
                'amount' => $payment->quantity,
                'related_payment_id' => $payment->id,
                'note' => $payment->meeting_pack_name,
                'occurred_at' => $now,
            ]);

            Log::channel('stripe')->info('追加面談の購入が完了し、残面談回数を加算しました。', [
                'payment_id' => $payment->id,
                'user_id' => $payment->user_id,
                'quantity' => $payment->quantity,
                'amount' => $payment->amount,
            ]);

            return true;
        });
    }

    private function matches(Payment $payment, StripeCheckoutSession $session): bool
    {
        return $session->amountTotal === $payment->amount
            && $session->currency === $payment->currency
            && ($session->clientReferenceId === null || $session->clientReferenceId === $payment->id);
    }
}
