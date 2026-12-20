<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use RuntimeException;

/**
 * Stripe API の呼び出しに失敗した(未設定・通信エラー・Stripe 側のエラー)ことを表す例外。
 */
final class StripeException extends RuntimeException {}
