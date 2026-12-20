<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\StripeWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\StripeTestHelpers;
use Tests\TestCase;

/**
 * Stripe からの決済結果の通知(Webhook)の受信を検証する。
 *
 * - 署名を検証できない通知(署名なし・改ざん・別のシークレット・古いタイムスタンプ・シークレット未設定)は 400 で拒否し、何も変えない
 * - 決済完了の通知で、購入した回数だけ残面談回数を加算する
 * - 同じ通知の再送・別の通知で同じ決済が届いても、加算は 1 回だけ
 * - 期限切れ / 決済失敗の通知では購入を失敗にし、残数は変えない
 * - 想定外の通知(対象外のイベント・本アプリにない決済)は 200 で受け流す
 */
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase, StripeTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeStripe();
    }

    private function pendingPayment(int $count = 5, int $price = 12000): Payment
    {
        $student = $this->learningStudent();

        return Payment::factory()->forPack($this->publishedPack($count, $price))->pending()->create(['user_id' => $student->id]);
    }

    public function test_webhook_endpoint_is_public_and_excluded_from_csrf(): void
    {
        $route = Route::getRoutes()->getByName('webhooks.stripe');

        $this->assertSame('webhooks/stripe', $route->uri());
        $this->assertSame(['POST'], $route->methods());
        $this->assertNotContains('auth', $route->gatherMiddleware());
        $this->assertContains(VerifyCsrfToken::class, $route->excludedMiddleware());
    }

    public function test_completed_event_marks_payment_succeeded_and_adds_quota(): void
    {
        $payment = $this->pendingPayment(5);
        $student = $payment->user;
        $before = $this->remaining($student);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, eventId: 'evt_completed_1'))
            ->assertOk()
            ->assertJson(['received' => true, 'outcome' => 'processed']);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame('pi_test_123', $payment->stripe_payment_intent_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($before + 5, $this->remaining($student));

        $tx = MeetingQuotaTransaction::query()->sole();
        $this->assertSame(MeetingQuotaTransactionType::Purchased, $tx->type);
        $this->assertSame(5, $tx->amount);
        $this->assertSame($payment->id, $tx->related_payment_id);
        $this->assertSame($student->id, $tx->user_id);

        $this->assertDatabaseHas('stripe_webhook_events', ['stripe_event_id' => 'evt_completed_1', 'type' => 'checkout.session.completed']);
    }

    public function test_redelivered_event_does_not_add_quota_twice(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);
        $event = $this->checkoutSessionEvent($payment, eventId: 'evt_dup');

        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'processed']);
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'duplicate']);
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'duplicate']);

        $this->assertSame($before + 5, $this->remaining($payment->user));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
        $this->assertSame(1, StripeWebhookEvent::query()->count());
    }

    public function test_different_events_for_same_payment_add_quota_only_once(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, 'checkout.session.completed'))->assertOk();
        $this->postStripeWebhook($this->checkoutSessionEvent($payment, 'checkout.session.async_payment_succeeded'))
            ->assertOk()
            ->assertJson(['outcome' => 'ignored']);

        $this->assertSame($before + 5, $this->remaining($payment->user));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
    }

    public function test_webhook_after_success_page_does_not_add_quota_twice(): void
    {
        $this->withoutVite();
        $payment = $this->pendingPayment(5);
        $student = $payment->user;
        $before = $this->remaining($student);

        $this->actingAs($student)->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))->assertOk();
        $this->postStripeWebhook($this->checkoutSessionEvent($payment))->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame($before + 5, $this->remaining($student));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
    }

    public function test_completed_but_unpaid_event_keeps_payment_pending(): void
    {
        $payment = $this->pendingPayment();
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, overrides: ['payment_status' => 'unpaid']))
            ->assertOk()
            ->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function tamperedSessions(): array
    {
        return [
            'amount differs' => [['amount_total' => 100]],
            'currency differs' => [['currency' => 'usd']],
            'reference differs' => [['client_reference_id' => '01JOTHERPAYMENTIDXXXXXXXXX']],
        ];
    }

    /**
     * @dataProvider tamperedSessions
     *
     * @param array<string, mixed> $overrides
     */
    public function test_mismatched_payment_details_do_not_add_quota(array $overrides): void
    {
        $payment = $this->pendingPayment(5, 12000);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, overrides: $overrides))->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
        $this->assertSame(0, MeetingQuotaTransaction::query()->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function failureEvents(): array
    {
        return [
            'expired' => ['checkout.session.expired'],
            'async payment failed' => ['checkout.session.async_payment_failed'],
        ];
    }

    /**
     * @dataProvider failureEvents
     */
    public function test_failure_events_mark_payment_failed_without_changing_quota(string $type): void
    {
        $payment = $this->pendingPayment();
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, $type, ['status' => 'expired', 'payment_status' => 'unpaid']))
            ->assertOk()
            ->assertJson(['outcome' => 'processed']);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertNotNull($payment->failed_at);
        $this->assertSame($before, $this->remaining($payment->user));
        $this->assertSame(0, MeetingQuotaTransaction::query()->count());
    }

    public function test_late_failure_event_does_not_revert_succeeded_payment(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment))->assertOk();
        $this->postStripeWebhook($this->checkoutSessionEvent($payment, 'checkout.session.expired'))->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame($before + 5, $this->remaining($payment->user));
    }

    public function test_failed_payment_is_not_credited_by_later_completed_event(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, 'checkout.session.expired'))->assertOk();
        $this->postStripeWebhook($this->checkoutSessionEvent($payment))->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidSignatures(): array
    {
        return [
            'no header' => ['none'],
            'wrong secret' => ['wrong-secret'],
            'tampered body' => ['tampered'],
            'too old' => ['old'],
            'malformed header' => ['malformed'],
        ];
    }

    /**
     * @dataProvider invalidSignatures
     */
    public function test_invalid_signature_is_rejected_without_changes(string $kind): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);
        $event = $this->checkoutSessionEvent($payment);

        $response = match ($kind) {
            'none' => $this->call('POST', route('webhooks.stripe'), [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($event)),
            'wrong-secret' => $this->postStripeWebhook($event, 'whsec_attacker'),
            'tampered' => $this->postTamperedWebhook($event),
            'old' => $this->postStripeWebhook($event, timestamp: time() - 301),
            'malformed' => $this->call('POST', route('webhooks.stripe'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 'garbage'], json_encode($event)),
        };

        $response->assertStatus(400)->assertJson(['message' => 'Invalid signature.']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
        $this->assertSame(0, StripeWebhookEvent::query()->count());
    }

    public function test_all_webhooks_are_rejected_when_secret_is_not_configured(): void
    {
        config(['services.stripe.webhook_secret' => null]);
        $payment = $this->pendingPayment();

        $this->postStripeWebhook($this->checkoutSessionEvent($payment), secret: '')->assertStatus(400);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function test_unrelated_event_type_is_acknowledged_and_ignored(): void
    {
        $payment = $this->pendingPayment();

        $this->postStripeWebhook([
            'id' => 'evt_other',
            'object' => 'event',
            'type' => 'customer.created',
            'data' => ['object' => ['id' => 'cus_123', 'object' => 'customer']],
        ])->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertDatabaseHas('stripe_webhook_events', ['stripe_event_id' => 'evt_other']);
    }

    public function test_unknown_checkout_session_is_acknowledged_and_ignored(): void
    {
        $payment = $this->pendingPayment();
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, overrides: ['id' => 'cs_test_not_ours']))
            ->assertOk()
            ->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
    }

    public function test_purchase_amount_and_count_are_kept_after_pack_is_changed(): void
    {
        $payment = $this->pendingPayment(5, 12000);
        MeetingPack::query()->whereKey($payment->meeting_pack_id)->update(['meeting_count' => 1, 'price' => 99999, 'name' => '改名後']);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment))->assertOk();

        $payment->refresh();
        $this->assertSame(12000, $payment->amount);
        $this->assertSame(5, $payment->quantity);
        $this->assertSame('5 回パック', $payment->meeting_pack_name);
        $this->assertSame($before + 5, $this->remaining($payment->user));
    }

    /**
     * 正しく署名した後で本文を書き換えた通知を送る。
     *
     * @param array<string, mixed> $event
     */
    private function postTamperedWebhook(array $event): TestResponse
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test_secret');
        $tampered = str_replace('"amount_total":12000', '"amount_total":1', $payload);

        return $this->call('POST', route('webhooks.stripe'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $tampered);
    }
}
