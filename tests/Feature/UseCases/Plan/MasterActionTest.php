<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanInvalidTransitionException;
use App\Exceptions\Plan\PlanNotDeletableException;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use App\UseCases\Plan\ArchiveAction;
use App\UseCases\Plan\DestroyAction;
use App\UseCases\Plan\PublishAction;
use App\UseCases\Plan\UnarchiveAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * プランマスタの状態遷移 Action と削除ガードのドメインルールを検証する。
 */
class MasterActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_archive_unarchive_record_updated_by(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $plan = app(PublishAction::class)($plan, $admin);
        $this->assertSame(PlanStatus::Published, $plan->status);
        $this->assertSame($admin->id, $plan->updated_by_user_id);

        $plan = app(ArchiveAction::class)($plan, $admin);
        $this->assertSame(PlanStatus::Archived, $plan->status);

        $plan = app(UnarchiveAction::class)($plan, $admin);
        $this->assertSame(PlanStatus::Draft, $plan->status);
    }

    public function test_invalid_transitions_throw(): void
    {
        $admin = User::factory()->admin()->create();

        $cases = [
            [PublishAction::class, Plan::factory()->archived()->create()],
            [ArchiveAction::class, Plan::factory()->draft()->create()],
            [UnarchiveAction::class, Plan::factory()->published()->create()],
        ];

        foreach ($cases as [$action, $plan]) {
            try {
                app($action)($plan, $admin);
                $this->fail($action.' が不正な状態から実行できてしまいました。');
            } catch (PlanInvalidTransitionException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_destroy_rejects_non_draft(): void
    {
        $this->expectException(PlanNotDeletableException::class);

        app(DestroyAction::class)(Plan::factory()->archived()->create());
    }

    public function test_destroy_rejects_referenced_draft(): void
    {
        $byUser = Plan::factory()->draft()->create();
        User::factory()->student()->graduated()->withPlan($byUser)->create();
        $byLog = Plan::factory()->draft()->create();
        UserPlanLog::factory()->create(['plan_id' => $byLog->id]);

        foreach ([$byUser, $byLog] as $plan) {
            try {
                app(DestroyAction::class)($plan);
                $this->fail('参照されているプランが削除できてしまいました。');
            } catch (PlanNotDeletableException) {
                $this->assertDatabaseHas('plans', ['id' => $plan->id]);
            }
        }
    }

    public function test_destroy_deletes_unreferenced_draft(): void
    {
        $plan = Plan::factory()->draft()->create();

        app(DestroyAction::class)($plan);

        $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
    }
}
