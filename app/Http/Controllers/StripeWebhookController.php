<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyStripeSignature;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Stripe からの決済結果の通知(Webhook)の受信窓口。認証なしの公開エンドポイント。
 *
 * 署名の検証は VerifyStripeSignature(stripe.signature)が行い、検証できない通知はここに届く前に 400 で拒否する。
 *
 * - 処理できた / 再送 / 対象外のイベント: 200(Stripe の再送を止める)
 * - 処理中の例外: 500(Stripe が時間をおいて再送する)
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, HandleStripeWebhookAction $action): JsonResponse
    {
        $event = $request->attributes->get(VerifyStripeSignature::EVENT_ATTRIBUTE);

        $outcome = $action($event);

        Log::channel('stripe')->info('Stripe の通知を受信しました。', [
            'event_id' => $event['id'],
            'type' => $event['type'],
            'outcome' => $outcome,
        ]);

        return response()->json(['received' => true, 'outcome' => $outcome]);
    }
}
