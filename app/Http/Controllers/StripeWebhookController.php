<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Stripe\InvalidStripeSignatureException;
use App\Services\Stripe\StripeWebhookVerifier;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Stripe からの決済結果の通知(Webhook)の受信窓口。認証なしの公開エンドポイントで、署名検証だけが正当性の担保。
 *
 * - 署名が検証できない: 400(処理しない)
 * - 処理できた / 再送 / 対象外のイベント: 200(Stripe の再送を止める)
 * - 処理中の例外: 500(Stripe が時間をおいて再送する)
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeWebhookVerifier $verifier, HandleStripeWebhookAction $action): JsonResponse
    {
        try {
            $event = $verifier->verify($request->getContent(), $request->header('Stripe-Signature'));
        } catch (InvalidStripeSignatureException $e) {
            Log::channel('stripe')->warning('署名を検証できない通知を拒否しました。', [
                'reason' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $outcome = $action($event);

        Log::channel('stripe')->info('Stripe の通知を受信しました。', [
            'event_id' => $event['id'],
            'type' => $event['type'],
            'outcome' => $outcome,
        ]);

        return response()->json(['received' => true, 'outcome' => $outcome]);
    }
}
