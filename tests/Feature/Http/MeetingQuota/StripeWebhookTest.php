<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripeTestHelpers;
use Tests\TestCase;

/**
 * Stripe からの決済結果の通知(Webhook)の受信を検証する。
 *
 * - 署名を検証できない通知(署名なし・改ざん・別のシークレット・古いタイムスタンプ・シークレット未設定)は 400 で拒否し、何も変えない
 * - 決済完了の通知で、購入した回数だけ残面談回数を加算する
 * - 同じ通知が何度届いても、加算は 1 回だけ
 * - 期限切れ / カードの拒否の通知では購入を失敗にし、残数は変えない
 * - カードを拒否された後、同じ決済画面で支払えたときは、失敗から完了に変えて加算する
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
        $this->assertContains('stripe.signature', $route->gatherMiddleware());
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
        $this->assertSame('pi_test_'.$payment->id, $payment->stripe_payment_intent_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($before + 5, $this->remaining($student));

        $tx = MeetingQuotaTransaction::query()->sole();
        $this->assertSame(MeetingQuotaTransactionType::Purchased, $tx->type);
        $this->assertSame(5, $tx->amount);
        $this->assertSame($payment->id, $tx->related_payment_id);
        $this->assertSame($student->id, $tx->user_id);
    }

    public function test_redelivered_event_does_not_add_quota_twice(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);
        $event = $this->checkoutSessionEvent($payment, eventId: 'evt_dup');

        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'processed']);
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'ignored']);
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame($before + 5, $this->remaining($payment->user));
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
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('tamperedSessions')]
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
            'card declined' => ['payment_intent.payment_failed'],
        ];
    }

    #[DataProvider('failureEvents')]
    public function test_failure_events_mark_payment_failed_without_changing_quota(string $type): void
    {
        $payment = $this->pendingPayment();
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->failureEvent($payment, $type))->assertOk()->assertJson(['outcome' => 'processed']);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertNotNull($payment->failed_at);
        $this->assertNull($payment->stripe_payment_intent_id);
        $this->assertSame($before, $this->remaining($payment->user));
        $this->assertSame(0, MeetingQuotaTransaction::query()->count());

        // 再送・2 回目の拒否では何も変わらない
        $this->postStripeWebhook($this->failureEvent($payment, $type))->assertOk()->assertJson(['outcome' => 'ignored']);
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);
    }

    #[DataProvider('failureEvents')]
    public function test_late_failure_event_does_not_revert_succeeded_payment(string $type): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment))->assertOk();
        $this->postStripeWebhook($this->failureEvent($payment, $type))->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame($before + 5, $this->remaining($payment->user));
    }

    public function test_payment_succeeds_with_another_card_after_decline(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->paymentFailedEvent($payment))->assertOk();
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);

        $completed = $this->checkoutSessionEvent($payment);
        $this->postStripeWebhook($completed)->assertOk()->assertJson(['outcome' => 'processed']);
        $this->postStripeWebhook($completed)->assertOk()->assertJson(['outcome' => 'ignored']);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertNull($payment->failed_at);
        $this->assertSame($before + 5, $this->remaining($payment->user));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
    }

    public function test_events_outside_the_three_supported_types_are_ignored(): void
    {
        $payment = $this->pendingPayment();

        foreach (['checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed'] as $type) {
            $this->postStripeWebhook($this->checkoutSessionEvent($payment, $type))->assertOk()->assertJson(['outcome' => 'ignored']);
        }

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function test_payment_failed_event_without_our_payment_id_is_ignored(): void
    {
        $payment = $this->pendingPayment();
        $event = $this->paymentFailedEvent($payment);
        $event['data']['object']['metadata'] = [];

        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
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

    #[DataProvider('invalidSignatures')]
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
     * @return array<string, mixed>
     */
    private function failureEvent(Payment $payment, string $type): array
    {
        return $type === 'payment_intent.payment_failed'
            ? $this->paymentFailedEvent($payment)
            : $this->checkoutSessionEvent($payment, $type, ['status' => 'expired', 'payment_status' => 'unpaid']);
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
