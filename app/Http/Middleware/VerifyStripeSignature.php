<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\MeetingQuota\StripeWebhookSignatureInvalidException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

/**
 * Stripe からの通知(Webhook)の署名を検証する Middleware(エイリアス: stripe.signature)。
 *
 * Stripe-Signature ヘッダの HMAC-SHA256 署名を、署名シークレット(STRIPE_WEBHOOK_SECRET)で検証する。
 * 公開エンドポイントの正当性はこの検証だけで担保するので、署名シークレットが未設定のときもすべて拒否する。
 * 検証できたイベントは、リクエストの属性 stripe_event に入れて Controller へ渡す。
 */
final class VerifyStripeSignature
{
    public const EVENT_ATTRIBUTE = 'stripe_event';

    /**
     * @throws StripeWebhookSignatureInvalidException
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $event = $this->verify($request);
        } catch (StripeWebhookSignatureInvalidException $e) {
            Log::channel('stripe')->warning('署名を検証できない通知を拒否しました。', [
                'reason' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            throw $e;
        }

        $request->attributes->set(self::EVENT_ATTRIBUTE, $event);

        return $next($request);
    }

    /**
     * @return array{id: string, type: string, object: array<string, mixed>}
     */
    private function verify(Request $request): array
    {
        $secret = (string) config('services.stripe.webhook_secret');
        $signature = (string) $request->header('Stripe-Signature');

        if ($secret === '') {
            throw new StripeWebhookSignatureInvalidException('STRIPE_WEBHOOK_SECRET が設定されていません。');
        }

        if ($signature === '') {
            throw new StripeWebhookSignatureInvalidException('Stripe-Signature ヘッダがありません。');
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                $signature,
                $secret,
                (int) config('services.stripe.webhook_tolerance', Webhook::DEFAULT_TOLERANCE),
            )->toArray();
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            throw new StripeWebhookSignatureInvalidException($e->getMessage(), $e);
        }

        $object = $event['data']['object'] ?? [];

        return [
            'id' => (string) ($event['id'] ?? ''),
            'type' => (string) ($event['type'] ?? ''),
            'object' => is_array($object) ? $object : [],
        ];
    }
}
