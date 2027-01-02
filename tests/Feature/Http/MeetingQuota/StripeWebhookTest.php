<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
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
#[Group('external-api')]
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

    public function test_different_events_for_the_same_session_add_quota_only_once(): void
    {
        // Stripe は、同じ決済の通知を別のイベント ID で送ることがある
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);

        $this->postStripeWebhook($this->checkoutSessionEvent($payment, eventId: 'evt_first'))->assertOk()->assertJson(['outcome' => 'processed']);
        $paidAt = $payment->refresh()->paid_at;
        $this->travel(1)->hours();
        $second = $this->checkoutSessionEvent($payment, overrides: ['payment_intent' => 'pi_other'], eventId: 'evt_second');
        $this->postStripeWebhook($second)->assertOk()->assertJson(['outcome' => 'ignored']);

        $payment->refresh();
        $this->assertSame('pi_test_'.$payment->id, $payment->stripe_payment_intent_id);
        $this->assertTrue($paidAt->equalTo($payment->paid_at));
        $this->assertSame($before + 5, $this->remaining($payment->user));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
    }

    public function test_event_redelivered_after_processing_failure_adds_quota_once(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);
        $event = $this->checkoutSessionEvent($payment, eventId: 'evt_retry');
        $failing = true;
        MeetingQuotaTransaction::creating(function () use (&$failing): void {
            if ($failing) {
                throw new RuntimeException('残数の加算に失敗');
            }
        });

        // 途中で失敗したら 500 を返し(Stripe が再送する)、購入は決済待ちのまま残る
        $this->postStripeWebhook($event)->assertStatus(500);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));

        $failing = false;
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'processed']);
        $this->postStripeWebhook($event)->assertOk()->assertJson(['outcome' => 'ignored']);
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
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
     * 正しい本文から、不正な [本文, 署名ヘッダ] を作る。
     *
     * @return array<string, array{0: Closure(self, string): array{0: string, 1: string|null}}>
     */
    public static function invalidSignatures(): array
    {
        return [
            '署名ヘッダなし' => [fn (self $t, string $payload) => [$payload, null]],
            '署名ヘッダが空' => [fn (self $t, string $payload) => [$payload, '']],
            '署名ヘッダの形式が違う' => [fn (self $t, string $payload) => [$payload, 'garbage']],
            '別のシークレットで署名' => [fn (self $t, string $payload) => [$payload, $t->stripeSignature($payload, 'whsec_attacker')]],
            '署名した後で本文を改ざん' => [fn (self $t, string $payload) => [
                str_replace('"amount_total":12000', '"amount_total":1', $payload),
                $t->stripeSignature($payload),
            ]],
            '許容誤差より古い' => [fn (self $t, string $payload) => [$payload, $t->stripeSignature($payload, timestamp: time() - 301)]],
            '許容誤差より未来' => [fn (self $t, string $payload) => [$payload, $t->stripeSignature($payload, timestamp: time() + 330)]],
            '古い署名のタイムスタンプだけを書き換え' => [fn (self $t, string $payload) => [
                $payload,
                str_replace('t='.(time() - 3600), 't='.time(), $t->stripeSignature($payload, timestamp: time() - 3600)),
            ]],
            '対応していない方式(v0)の署名だけ' => [fn (self $t, string $payload) => [$payload, str_replace('v1=', 'v0=', $t->stripeSignature($payload))]],
        ];
    }

    /**
     * @param Closure(self, string): array{0: string, 1: string|null} $forge
     */
    #[DataProvider('invalidSignatures')]
    public function test_invalid_signature_is_rejected_without_changes(Closure $forge): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment->user);
        $payload = json_encode($this->checkoutSessionEvent($payment), JSON_THROW_ON_ERROR);

        $this->postRawStripeWebhook(...$forge($this, $payload))
            ->assertStatus(400)
            ->assertExactJson(['message' => 'Invalid signature.']);

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($payment->user));
        $this->assertSame(0, MeetingQuotaTransaction::query()->count());

        // 拒否した通知が、後から届く正規の通知の処理を妨げない
        $this->postRawStripeWebhook($payload, $this->stripeSignature($payload))->assertOk()->assertJson(['outcome' => 'processed']);
        $this->assertSame($before + 5, $this->remaining($payment->user));
    }

    public function test_signature_within_tolerance_is_accepted(): void
    {
        $payment = $this->pendingPayment();

        // 許容誤差は 300 秒。テスト中に秒が進んでも結果が変わらないよう、少し内側で確かめる
        $this->postStripeWebhook($this->checkoutSessionEvent($payment), timestamp: time() - 280)
            ->assertOk()
            ->assertJson(['outcome' => 'processed']);
    }

    public function test_one_valid_signature_is_enough_while_secret_is_being_rotated(): void
    {
        // シークレットの入れ替え中は、新旧 2 つのシークレットによる署名が並んで届く
        $payment = $this->pendingPayment();
        $payload = json_encode($this->checkoutSessionEvent($payment), JSON_THROW_ON_ERROR);
        $timestamp = time();
        $other = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_rotated');
        $valid = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test_secret');

        $this->postRawStripeWebhook($payload, "t={$timestamp},v1={$other},v1={$valid}")
            ->assertOk()
            ->assertJson(['outcome' => 'processed']);
    }

    public function test_signed_but_non_json_body_is_rejected(): void
    {
        $this->postRawStripeWebhook('not-json', $this->stripeSignature('not-json'))->assertStatus(400);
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
}
