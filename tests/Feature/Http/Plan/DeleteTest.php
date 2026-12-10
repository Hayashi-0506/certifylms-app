<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * プラン削除の条件(下書き かつ 受講者・プラン履歴から参照されていない場合のみ)と、削除ボタンの出し分けを検証する。
 */
class DeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_unreferenced_draft_plan_can_be_deleted(): void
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
                ->assertDontSee('このプランを削除しますか');

            $this->actingAs($admin)->delete(route('admin.plans.destroy', $plan))->assertForbidden();

            $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        }
    }

    public function test_draft_plan_referenced_by_any_user_cannot_be_deleted(): void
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
                ->assertDontSee('このプランを削除しますか');

            $this->actingAs($admin)->delete(route('admin.plans.destroy', $plan))->assertForbidden();

            $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        }
    }

    public function test_draft_plan_referenced_by_plan_log_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();
        UserPlanLog::factory()->create(['plan_id' => $plan->id]);

        $this->actingAs($admin)->delete(route('admin.plans.destroy', $plan))->assertForbidden();

        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
    }
}
