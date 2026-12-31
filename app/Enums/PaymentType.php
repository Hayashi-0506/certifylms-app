<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 決済(Payment)の種別。現在は追加面談パックの購入だけなので、extra_meeting_quota 固定。
 */
enum PaymentType: string
{
    case ExtraMeetingQuota = 'extra_meeting_quota';

    public function label(): string
    {
        return match ($this) {
            self::ExtraMeetingQuota => '追加面談購入',
        };
    }
}
