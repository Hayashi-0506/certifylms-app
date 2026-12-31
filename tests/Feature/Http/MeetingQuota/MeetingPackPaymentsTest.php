<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\MeetingPackSeeder;
use Database\Seeders\PaymentSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StripeTestHelpers;
use Tests\TestCase;

/**
 * 購入記録が管理画面・面談回数履歴・初期データに正しく出ることを検証する。
 */
class MeetingPackPaymentsTest extends TestCase
{
    use RefreshDatabase, StripeTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_admin_pack_detail_lists_payments_with_status(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $pack = $this->publishedPack(5, 12000, '5 回パック');
        $buyer = User::factory()->student()->inProgress()->create(['name' => '購入者太郎']);
        Payment::factory()->forPack($pack)->succeeded()->create(['user_id' => $buyer->id]);
        Payment::factory()->forPack($pack)->pending()->create();
        Payment::factory()->forPack($pack)->failed()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', $pack))
            ->assertOk()
            ->assertSee('購入者太郎')
            ->assertSee('完了')
            ->assertSee('決済待ち')
            ->assertSee('失敗')
            ->assertDontSee('この SKU の購入はまだありません。');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index'))
            ->assertOk()
            ->assertSee('3 件');
    }

    public function test_admin_pack_detail_shows_at_most_20_recent_payments(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $pack = $this->publishedPack();
        $buyer = User::factory()->student()->inProgress()->create();
        Payment::factory()->forPack($pack)->count(21)->create(['user_id' => $buyer->id]);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.show', $pack))->assertOk();

        $this->assertCount(20, $response->viewData('plan')->payments);
    }

    public function test_pack_with_payments_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $pack = MeetingPack::factory()->archived()->create();
        $payment = Payment::factory()->forPack($pack)->succeeded()->create();

        // 論理削除した購入記録しか残っていなくても、面談パックは削除できない
        foreach ([false, true] as $softDeleted) {
            if ($softDeleted) {
                $payment->delete();
            }

            $this->actingAs($admin)
                ->from(route('admin.meeting-packs.show', $pack))
                ->delete(route('admin.meeting-packs.destroy', $pack))
                ->assertRedirect(route('admin.meeting-packs.show', $pack))
                ->assertSessionHas('error', 'この面談パックは購入記録があるため削除できません。');

            $this->assertModelExists($pack);
        }

        $this->assertSoftDeleted($payment);
    }

    public function test_seeder_creates_payments_in_each_status_and_credits_only_succeeded(): void
    {
        $this->seed(UserSeeder::class);
        $this->seed(MeetingPackSeeder::class);

        $student = User::query()->where('email', 'student@certify-lms.test')->sole();
        $noQuota = User::query()->where('email', 'student-noquota@certify-lms.test')->sole();
        $studentBefore = $this->remaining($student);
        $noQuotaBefore = $this->remaining($noQuota);

        $this->seed(PaymentSeeder::class);

        $this->assertEqualsCanonicalizing(
            [PaymentStatus::Succeeded, PaymentStatus::Pending, PaymentStatus::Failed],
            $student->payments()->get()->pluck('status')->all(),
        );
        $this->assertSame($studentBefore + 5, $this->remaining($student));
        $this->assertSame($noQuotaBefore, $this->remaining($noQuota));

        // 加算の記録は完了した購入にだけある
        $succeededIds = Payment::query()->where('status', PaymentStatus::Succeeded->value)->pluck('id')->sort()->values()->all();
        $creditedIds = MeetingQuotaTransaction::query()->whereNotNull('related_payment_id')->pluck('related_payment_id')->sort()->values()->all();
        $this->assertSame($succeededIds, $creditedIds);
    }
}
