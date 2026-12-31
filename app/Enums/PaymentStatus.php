<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 追加面談購入(Payment)の決済状態。
 *
 * pending → succeeded(決済完了、残面談回数を加算) / failed(カードの拒否・期限切れ)。
 * failed → succeeded もある(カードを拒否された後、同じ決済画面で別のカードを使って支払えたとき)。
 * refunded は Stripe ダッシュボードでの手動返金を記録するための値で、本チケットでは遷移させない。
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '決済待ち',
            self::Succeeded => '完了',
            self::Failed => '失敗',
            self::Refunded => '返金済み',
        };
    }
}
