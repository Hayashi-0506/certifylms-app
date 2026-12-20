<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Models\Payment;

/**
 * CreateCheckoutAction の結果。保存した決済待ちの Payment と、受講生を送り出す決済画面(Stripe Checkout)の URL。
 */
final class CreateCheckoutResult
{
    public function __construct(
        public readonly Payment $payment,
        public readonly string $checkoutUrl,
    ) {}
}
