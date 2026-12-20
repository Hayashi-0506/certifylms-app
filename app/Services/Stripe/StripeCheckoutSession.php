<?php

declare(strict_types=1);

namespace App\Services\Stripe;

/**
 * Stripe Checkout Session のうち、本アプリが使う値だけを持つ値オブジェクト。
 *
 * - status: open / complete / expired
 * - paymentStatus: paid / unpaid / no_payment_required
 */
final class StripeCheckoutSession
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $url,
        public readonly ?string $status,
        public readonly ?string $paymentStatus,
        public readonly ?int $amountTotal,
        public readonly ?string $currency,
        public readonly ?string $paymentIntentId,
        public readonly ?string $clientReferenceId,
    ) {}

    /**
     * Stripe から受け取った Checkout Session(API の戻り値 / Webhook の data.object)を変換する。
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $paymentIntent = $data['payment_intent'] ?? null;
        if (is_array($paymentIntent)) {
            $paymentIntent = $paymentIntent['id'] ?? null;
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            url: isset($data['url']) ? (string) $data['url'] : null,
            status: isset($data['status']) ? (string) $data['status'] : null,
            paymentStatus: isset($data['payment_status']) ? (string) $data['payment_status'] : null,
            amountTotal: isset($data['amount_total']) ? (int) $data['amount_total'] : null,
            currency: isset($data['currency']) ? strtolower((string) $data['currency']) : null,
            paymentIntentId: is_string($paymentIntent) ? $paymentIntent : null,
            clientReferenceId: isset($data['client_reference_id']) ? (string) $data['client_reference_id'] : null,
        );
    }

    public function isPaid(): bool
    {
        return $this->paymentStatus === 'paid';
    }
}
