<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Models\Payment;
use App\Models\StripeWebhookEvent;
use App\Services\Stripe\StripeCheckoutSession;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 署名検証済みの Stripe イベントを処理するユースケース。
 *
 * | イベント | 処理 |
 * |---|---|
 * | checkout.session.completed(支払い済み) | 購入を完了にして残面談回数を加算 |
 * | checkout.session.async_payment_succeeded | 同上 |
 * | checkout.session.expired | 購入を失敗にする(残数は変えない) |
 * | checkout.session.async_payment_failed | 同上 |
 * | 上記以外 / 本アプリが作っていない Checkout Session | 何もしない(受信は記録する) |
 *
 * 同じイベントの再送は stripe_webhook_events の一意制約で 2 回目以降を読み飛ばす。
 * 加算そのものも CompletePaymentAction が Payment の状態で 1 回に限るので、別イベントで同じ決済が届いても二重加算しない。
 * 処理中に例外が出たときはイベントを記録せずに投げ直し、Stripe の再送で処理し直せるようにする。
 */
final class HandleStripeWebhookAction
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const IGNORED = 'ignored';

    public function __construct(
        private readonly CompletePaymentAction $completePayment,
        private readonly FailPaymentAction $failPayment,
    ) {}

    /**
     * @param array{id: string, type: string, object: array<string, mixed>} $event
     *
     * @return self::PROCESSED|self::DUPLICATE|self::IGNORED
     */
    public function __invoke(array $event): string
    {
        try {
            return DB::transaction(function () use ($event): string {
                if (StripeWebhookEvent::query()->where('stripe_event_id', $event['id'])->exists()) {
                    return self::DUPLICATE;
                }

                $outcome = $this->dispatch($event);

                StripeWebhookEvent::create([
                    'stripe_event_id' => $event['id'],
                    'type' => $event['type'],
                    'processed_at' => now(),
                ]);

                return $outcome;
            });
        } catch (UniqueConstraintViolationException) {
            // 同じイベントがほぼ同時に 2 通届き、もう一方が先に記録した
            return self::DUPLICATE;
        }
    }

    /**
     * @param array{id: string, type: string, object: array<string, mixed>} $event
     */
    private function dispatch(array $event): string
    {
        $type = $event['type'];

        if (! str_starts_with($type, 'checkout.session.')) {
            return self::IGNORED;
        }

        $session = StripeCheckoutSession::fromArray($event['object']);

        if (! Payment::query()->where('stripe_checkout_session_id', $session->id)->exists()) {
            Log::channel('stripe')->warning('本アプリの購入記録にない Checkout Session の通知を受け取りました。', [
                'event_id' => $event['id'],
                'type' => $type,
                'session_id' => $session->id,
            ]);

            return self::IGNORED;
        }

        return match ($type) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded' => ($this->completePayment)($session) ? self::PROCESSED : self::IGNORED,
            'checkout.session.expired',
            'checkout.session.async_payment_failed' => ($this->failPayment)($session->id) ? self::PROCESSED : self::IGNORED,
            default => self::IGNORED,
        };
    }
}
