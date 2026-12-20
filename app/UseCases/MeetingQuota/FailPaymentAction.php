<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * 決済画面の期限切れ・決済失敗の通知を受けて、決済待ちの購入を「失敗」にするユースケース。残面談回数は変えない。
 *
 * 決済待ち(pending)のときだけ変える。完了済みの購入が後から届いた通知で失敗に戻ることはない。
 */
final class FailPaymentAction
{
    /**
     * @return bool 失敗にしたら true
     */
    public function __invoke(string $sessionId): bool
    {
        return DB::transaction(function () use ($sessionId): bool {
            $payment = Payment::query()
                ->where('stripe_checkout_session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($payment === null || $payment->status !== PaymentStatus::Pending) {
                return false;
            }

            $payment->forceFill([
                'status' => PaymentStatus::Failed,
                'failed_at' => now(),
            ])->save();

            return true;
        });
    }
}
