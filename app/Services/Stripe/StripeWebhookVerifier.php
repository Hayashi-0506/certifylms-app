<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe からの通知(Webhook)の署名を検証し、イベントを取り出す。
 *
 * Stripe-Signature ヘッダの HMAC-SHA256 署名を、Stripe ダッシュボード(または Stripe CLI)が発行した
 * 署名シークレットで検証する。署名が一致しない・タイムスタンプが許容誤差より古い通知は拒否する。
 * 公開エンドポイントの正当性はこの検証だけで担保するので、署名シークレット未設定のときもすべて拒否する。
 */
final class StripeWebhookVerifier
{
    public function __construct(
        private readonly ?string $secret,
        private readonly int $tolerance = Webhook::DEFAULT_TOLERANCE,
    ) {}

    /**
     * @return array{id: string, type: string, object: array<string, mixed>}
     *
     * @throws InvalidStripeSignatureException
     */
    public function verify(string $payload, ?string $signatureHeader): array
    {
        if ($this->secret === null || $this->secret === '') {
            throw new InvalidStripeSignatureException('STRIPE_WEBHOOK_SECRET が設定されていません。');
        }

        if ($signatureHeader === null || $signatureHeader === '') {
            throw new InvalidStripeSignatureException('Stripe-Signature ヘッダがありません。');
        }

        try {
            $event = Webhook::constructEvent($payload, $signatureHeader, $this->secret, $this->tolerance);
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            throw new InvalidStripeSignatureException($e->getMessage(), previous: $e);
        }

        $data = $event->toArray();
        $object = $data['data']['object'] ?? [];

        return [
            'id' => (string) ($data['id'] ?? ''),
            'type' => (string) ($data['type'] ?? ''),
            'object' => is_array($object) ? $object : [],
        ];
    }
}
