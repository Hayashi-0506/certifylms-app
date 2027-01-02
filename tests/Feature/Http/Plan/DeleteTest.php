<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * プラン削除の条件(下書き かつ 受講者が紐づいていない場合のみ)と、条件違反時に元画面へ戻して Flash error を出すことを検証する。
 */
class DeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_plan_without_users_can_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)
            ->get(route('admin.plans.show', $plan))
            ->assertSee('このプランを削除しますか');

        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $plan))
            ->assertRedirect(route('admin.plans.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
    }

    public function test_published_and_archived_plans_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([Plan::factory()->published()->create(), Plan::factory()->archived()->create()] as $plan) {
            $this->actingAs($admin)
                ->get(route('admin.plans.show', $plan))
                ->assertSee('このプランを削除しますか');

            $this->actingAs($admin)
                ->from(route('admin.plans.show', $plan))
                ->delete(route('admin.plans.destroy', $plan))
                ->assertRedirect(route('admin.plans.show', $plan))
                ->assertSessionHas('error', '下書き状態のプランのみ削除できます。');

            $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        }
    }

    public function test_draft_plan_linked_to_any_user_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $withStudent = Plan::factory()->draft()->create();
        User::factory()->student()->inProgress()->withPlan($withStudent)->create();
        $withGraduate = Plan::factory()->draft()->create();
        User::factory()->student()->graduated()->withPlan($withGraduate)->create();
        $withWithdrawn = Plan::factory()->draft()->create();
        User::factory()->student()->withdrawn()->withPlan($withWithdrawn)->create()->delete();

        foreach ([$withStudent, $withGraduate, $withWithdrawn] as $plan) {
            $this->actingAs($admin)
                ->get(route('admin.plans.show', $plan))
                ->assertSee('このプランを削除しますか');

            $this->actingAs($admin)
                ->from(route('admin.plans.show', $plan))
                ->delete(route('admin.plans.destroy', $plan))
                ->assertRedirect(route('admin.plans.show', $plan))
                ->assertSessionHas('error', 'このプランは受講者が紐づいているため削除できません。');

            $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        }
    }

    public function test_draft_plan_with_only_history_cannot_be_deleted(): void
    {
        $plan = Plan::factory()->draft()->create();
        UserPlanLog::factory()->for($plan)->create();

        $this->assertFalse($plan->hasLinkedUsers());
        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.plans.show', $plan))
            ->delete(route('admin.plans.destroy', $plan))
            ->assertRedirect(route('admin.plans.show', $plan))
            ->assertSessionHas('error', 'このプランは過去の利用履歴が残っているため削除できません。');

        $this->assertModelExists($plan);
    }
}
