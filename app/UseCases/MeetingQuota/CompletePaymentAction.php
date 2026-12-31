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
 * Stripe からの通知(Webhook)の受信時だけに呼ばれる。同じ通知が何度届いても、加算は 1 回だけになるようにする。
 *
 * - stripe_checkout_session_id で Payment の行を lockForUpdate してから状態を見る。すでに完了なら何もしない
 * - 失敗(failed)からも完了にする。カードを拒否されると payment_intent.payment_failed で失敗になるが、
 *   決済画面は有効期限まで開いたままで、同じ画面で別のカードを使って支払えるため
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

            if ($payment === null) {
                Log::channel('stripe')->warning('本アプリの購入記録にない Checkout Session の完了通知を受け取りました。', [
                    'session_id' => $session->id,
                ]);

                return false;
            }

            if (! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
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
                'stripe_payment_intent_id' => $session->paymentIntentId,
                'paid_at' => $now,
                'failed_at' => null,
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
