<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Models\Payment;

/**
 * 決済画面の期限切れ・カードの拒否の通知を受けて、決済待ちの購入を「失敗」にするユースケース。残面談回数は変えない。
 *
 * 「決済待ちなら」という条件つきの UPDATE 1 文で変えるので、完了の処理と同時に届いても、
 * 完了した購入が失敗に戻ることはない。
 */
final class FailPaymentAction
{
    /**
     * @return bool 失敗にしたら true(すでに完了・失敗しているなら false)
     */
    public function __invoke(Payment $payment): bool
    {
        return Payment::query()
            ->whereKey($payment->id)
            ->where('status', PaymentStatus::Pending->value)
            ->update([
                'status' => PaymentStatus::Failed->value,
                'failed_at' => now(),
            ]) === 1;
    }
}
