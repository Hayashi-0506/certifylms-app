<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use RuntimeException;

/**
 * Stripe からの通知(Webhook)の署名を検証できなかったことを表す例外。
 * 署名がない / 改ざんされている / 古すぎる / 署名シークレットが未設定 / 本文が JSON でない、のいずれか。
 */
final class InvalidStripeSignatureException extends RuntimeException {}
