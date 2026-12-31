<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\UserStatus;
use App\Exceptions\MeetingQuota\MeetingPackNotPublishedException;
use App\Exceptions\MeetingQuota\UserNotInProgressException;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\Stripe\StripeException;
use App\Services\Stripe\StripeGateway;
use Illuminate\Support\Str;

/**
 * 受講生が選んだ面談パックの決済画面(Stripe Checkout)を作り、決済待ちの購入記録を残すユースケース。
 *
 * 1. 受講生が学習中か、面談パックが公開中かを確かめる(CheckoutRequest でも検証するが、ここでも確かめる二重防御)
 * 2. 先に Payment ID を採番し、Stripe のセッションに client_reference_id / metadata として渡す
 * 3. セッションを作れたら、金額・回数・パック名を控えとして Payment(決済待ち)を保存する
 *
 * Stripe でセッションを作れなかったときは何も保存しない(StripeException をそのまま投げる)。
 * 残面談回数はここでは増やさない。決済完了を Stripe から確かめてから CompletePaymentAction で加算する。
 */
final class CreateCheckoutAction
{
    public function __construct(
        private readonly StripeGateway $stripe,
    ) {}

    /**
     * @throws UserNotInProgressException 学習中でない受講生
     * @throws MeetingPackNotPublishedException 公開中でない面談パック
     * @throws StripeException 決済画面を作れなかった
     */
    public function __invoke(User $student, MeetingPack $pack): CreateCheckoutResult
    {
        if ($student->status !== UserStatus::InProgress) {
            throw new UserNotInProgressException;
        }

        if ($pack->status !== MeetingPackStatus::Published) {
            throw new MeetingPackNotPublishedException;
        }

        $paymentId = (string) Str::ulid();

        $session = $this->stripe->createCheckoutSession(
            paymentId: $paymentId,
            productName: "{$pack->name}(追加面談 {$pack->meeting_count} 回)",
            amount: $pack->price,
            customerEmail: $student->email,
            successUrl: route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: route('dashboard.index'),
            expiresAt: now()->addMinutes(max(30, (int) config('services.stripe.checkout_expires_minutes', 30)))->getTimestamp(),
        );

        $payment = new Payment([
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'type' => PaymentType::ExtraMeetingQuota,
            'meeting_pack_name' => $pack->name,
            'amount' => $pack->price,
            'quantity' => $pack->meeting_count,
            'currency' => Payment::CURRENCY,
            'status' => PaymentStatus::Pending,
            'stripe_checkout_session_id' => $session->id,
        ]);
        $payment->id = $paymentId;
        $payment->save();

        // 決済画面の URL は一度きりで有効期限もあるので保存しない
        return new CreateCheckoutResult($payment, (string) $session->url);
    }
}
