<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stripe からの通知(Webhook)の署名を検証できなかったときの例外(HTTP 400)。
 * 署名がない / 改ざんされている / 古すぎる / 署名シークレットが未設定 / 本文が JSON でない、のいずれか。
 *
 * 理由はログにだけ残し、応答には含めない。
 */
final class StripeWebhookSignatureInvalidException extends HttpException
{
    public function __construct(string $reason, ?Throwable $previous = null)
    {
        parent::__construct(400, $reason, $previous);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Invalid signature.'], $this->getStatusCode());
    }
}
