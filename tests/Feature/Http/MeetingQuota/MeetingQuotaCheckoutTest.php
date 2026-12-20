<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StripeTestHelpers;
use Tests\TestCase;

/**
 * 追加面談の購入動線(購入画面 → 決済画面 → 完了画面)を検証する。
 *
 * - 学習中の受講生だけが使える(コーチ・管理者・招待中 / 卒業 / 退会の受講生は 403、未ログインはログイン画面へ)
 * - 購入画面には公開中の面談パックだけが並ぶ
 * - 公開中でない面談パックは ID を直接送っても買えない
 * - 決済画面へ進むと決済待ちの購入記録(金額・回数の控えつき)ができ、残数はまだ増えない
 * - 完了画面で Stripe に決済状態を確かめ、支払い済みなら残数を 1 回だけ加算する
 */
class MeetingQuotaCheckoutTest extends TestCase
{
    use RefreshDatabase, StripeTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->useFakeStripe();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deniedUsers(): array
    {
        return [
            'coach' => ['coach'],
            'admin' => ['admin'],
            'invited student' => ['invited'],
            'graduated student' => ['graduated'],
            'withdrawn student' => ['withdrawn'],
        ];
    }

    /**
     * @dataProvider deniedUsers
     */
    public function test_only_learning_students_can_purchase(string $kind): void
    {
        $user = match ($kind) {
            'coach' => User::factory()->coach()->inProgress()->create(),
            'admin' => User::factory()->admin()->inProgress()->create(),
            'invited' => User::factory()->student()->invited()->create(),
            'graduated' => User::factory()->student()->graduated()->create(),
            'withdrawn' => User::factory()->student()->withdrawn()->create(),
        };
        $pack = $this->publishedPack();

        $this->actingAs($user)->get(route('meeting-quota.checkout.select'))->assertForbidden();
        $this->actingAs($user)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertForbidden();
        $this->actingAs($user)->get(route('meeting-quota.success', ['session_id' => 'cs_x']))->assertForbidden();

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame([], $this->stripe->created);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $pack = $this->publishedPack();

        $this->get(route('meeting-quota.checkout.select'))->assertRedirect(route('login'));
        $this->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertRedirect(route('login'));
        $this->get(route('meeting-quota.success'))->assertRedirect(route('login'));
    }

    public function test_select_page_lists_only_published_packs_in_order(): void
    {
        $student = $this->learningStudent();
        MeetingPack::factory()->published()->withCount(10)->withPrice(21000)->create(['name' => '10 回パック', 'sort_order' => 30]);
        MeetingPack::factory()->published()->withCount(1)->withPrice(3000)->create(['name' => '1 回パック', 'sort_order' => 10]);
        MeetingPack::factory()->draft()->create(['name' => '下書きパック']);
        MeetingPack::factory()->archived()->create(['name' => '販売終了パック']);

        $this->actingAs($student)
            ->get(route('meeting-quota.checkout.select'))
            ->assertOk()
            ->assertSeeInOrder(['1 回パック', '¥3,000', '10 回パック', '¥21,000'])
            ->assertDontSee('下書きパック')
            ->assertDontSee('販売終了パック');
    }

    public function test_select_page_shows_empty_state_without_published_packs(): void
    {
        MeetingPack::factory()->draft()->create();

        $this->actingAs($this->learningStudent())
            ->get(route('meeting-quota.checkout.select'))
            ->assertOk()
            ->assertSee('現在ご購入いただける面談パックはありません');
    }

    public function test_checkout_redirects_to_stripe_and_records_pending_payment(): void
    {
        $student = $this->learningStudent();
        $pack = $this->publishedPack(5, 12000, '5 回パック');
        $before = $this->remaining($student);

        $response = $this->actingAs($student)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id]);

        $payment = Payment::query()->sole();
        $created = $this->stripe->created[0];

        $response->assertStatus(303)->assertRedirect(route('meeting-quota.success').'?session_id='.$payment->stripe_checkout_session_id);

        $this->assertSame($student->id, $payment->user_id);
        $this->assertSame($pack->id, $payment->meeting_pack_id);
        $this->assertSame('5 回パック', $payment->meeting_pack_name);
        $this->assertSame(12000, $payment->amount);
        $this->assertSame(5, $payment->quantity);
        $this->assertSame('jpy', $payment->currency);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame($created['sessionId'], $payment->stripe_checkout_session_id);

        // Stripe には購入記録の ID・金額・戻り先を渡す
        $this->assertSame($payment->id, $created['paymentId']);
        $this->assertSame(12000, $created['amount']);
        $this->assertSame($student->email, $created['customerEmail']);
        $this->assertSame(route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}', $created['successUrl']);
        $this->assertSame(route('meeting-quota.checkout.select'), $created['cancelUrl']);
        $this->assertGreaterThanOrEqual(now()->addMinutes(29)->getTimestamp(), $created['expiresAt']);

        // 決済が終わるまで残数は変わらない
        $this->assertSame($before, $this->remaining($student));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unpurchasablePacks(): array
    {
        return [
            'draft' => ['draft'],
            'archived' => ['archived'],
            'missing' => ['missing'],
            'empty' => ['empty'],
        ];
    }

    /**
     * @dataProvider unpurchasablePacks
     */
    public function test_unpublished_pack_cannot_be_purchased_even_by_direct_request(string $kind): void
    {
        $student = $this->learningStudent();
        $id = match ($kind) {
            'draft' => MeetingPack::factory()->draft()->create()->id,
            'archived' => MeetingPack::factory()->archived()->create()->id,
            'missing' => '01JZZZZZZZZZZZZZZZZZZZZZZZ',
            'empty' => '',
        };

        $this->actingAs($student)
            ->from(route('meeting-quota.checkout.select'))
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $id])
            ->assertRedirect(route('meeting-quota.checkout.select'))
            ->assertSessionHas('error', $kind === 'empty' ? '面談パックを選択してください。' : '選択された面談パックは現在購入できません。');

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame([], $this->stripe->created);
    }

    public function test_stripe_failure_returns_to_select_page_without_recording(): void
    {
        $this->stripe->failCreate = true;
        $pack = $this->publishedPack();

        $this->actingAs($this->learningStudent())
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(route('meeting-quota.checkout.select'))
            ->assertSessionHas('error', '決済画面を開けませんでした。時間をおいてもう一度お試しください。');

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_success_page_confirms_payment_and_adds_quota_once(): void
    {
        $student = $this->learningStudent();
        $pack = $this->publishedPack(5, 12000, '5 回パック');
        $payment = Payment::factory()->forPack($pack)->pending()->create(['user_id' => $student->id]);
        $before = $this->remaining($student);

        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk()
            ->assertSee('お支払いが完了しました')
            ->assertSee('5 回パック')
            ->assertSee('¥12,000')
            ->assertSee('完了');

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($before + 5, $this->remaining($student));

        $tx = MeetingQuotaTransaction::query()->sole();
        $this->assertSame(MeetingQuotaTransactionType::Purchased, $tx->type);
        $this->assertSame(5, $tx->amount);
        $this->assertSame($payment->id, $tx->related_payment_id);

        // 再読み込みしても二重に加算しない(Stripe にも問い合わせない)
        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk();
        $this->assertSame($before + 5, $this->remaining($student));
        $this->assertSame(1, MeetingQuotaTransaction::query()->count());
        $this->assertCount(1, $this->stripe->retrieved);
    }

    public function test_full_purchase_flow_is_reflected_on_meeting_screens(): void
    {
        $student = $this->learningStudent();
        $pack = $this->publishedPack(1, 3000, '1 回パック');
        $before = $this->remaining($student);

        $redirect = $this->actingAs($student)
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->headers->get('Location');

        $this->actingAs($student)->get($redirect)->assertOk();

        $this->assertSame($before + 1, $this->remaining($student));
        $this->actingAs($student)
            ->get(route('meeting-quota.history'))
            ->assertOk()
            ->assertSee('残面談回数')
            ->assertSee(($before + 1).' 回')
            ->assertSee('1 回パック')
            ->assertSee('+1 回');
    }

    public function test_success_page_keeps_payment_pending_when_not_paid_yet(): void
    {
        $student = $this->learningStudent();
        $payment = Payment::factory()->forPack($this->publishedPack())->pending()->create(['user_id' => $student->id]);
        $this->stripe->sessionOverrides[$payment->stripe_checkout_session_id] = ['status' => 'open', 'payment_status' => 'unpaid'];
        $before = $this->remaining($student);

        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk()
            ->assertSee('決済待ち');

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($student));
    }

    public function test_success_page_still_renders_when_stripe_is_unreachable(): void
    {
        $student = $this->learningStudent();
        $payment = Payment::factory()->forPack($this->publishedPack())->pending()->create(['user_id' => $student->id]);
        $this->stripe->failRetrieve = true;

        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk()
            ->assertSee('決済待ち');

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function test_success_page_does_not_add_quota_when_amount_differs(): void
    {
        $student = $this->learningStudent();
        $payment = Payment::factory()->forPack($this->publishedPack(5, 12000))->pending()->create(['user_id' => $student->id]);
        $this->stripe->sessionOverrides[$payment->stripe_checkout_session_id] = ['amount_total' => 100];
        $before = $this->remaining($student);

        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($student));
    }

    public function test_success_page_ignores_other_students_payment(): void
    {
        $owner = $this->learningStudent();
        $other = $this->learningStudent();
        $payment = Payment::factory()->forPack($this->publishedPack(5, 12000, '5 回パック'))->pending()->create(['user_id' => $owner->id]);
        $before = $this->remaining($owner);

        $this->actingAs($other)
            ->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk()
            ->assertDontSee('¥12,000');

        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame($before, $this->remaining($owner));
        $this->assertSame([], $this->stripe->retrieved);
    }

    public function test_success_page_without_session_id_shows_generic_message(): void
    {
        $this->actingAs($this->learningStudent())
            ->get(route('meeting-quota.success'))
            ->assertOk()
            ->assertSee('お支払いが完了しました')
            ->assertDontSee('決済ステータス');
    }

    public function test_purchase_link_is_shown_only_to_students(): void
    {
        $this->publishedPack();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();

        foreach ([$coach, $admin] as $user) {
            $this->actingAs($user)
                ->get(route('dashboard.index'))
                ->assertOk()
                ->assertDontSee(route('meeting-quota.checkout.select'));
        }
    }
}
