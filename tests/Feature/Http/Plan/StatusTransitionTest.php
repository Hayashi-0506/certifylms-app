<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * プランの状態遷移(下書き → 公開中 → アーカイブ → 下書き)と、不正な順序の拒否を検証する。
 */
class StatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_lifecycle(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.publish', $plan))
            ->assertRedirect(route('admin.plans.show', $plan))
            ->assertSessionHas('success');
        $this->assertSame(PlanStatus::Published, $plan->refresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.plans.archive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Archived, $plan->refresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.plans.unarchive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Draft, $plan->refresh()->status);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidTransitions(): array
    {
        return [
            '公開中を公開' => ['publish', 'published'],
            'アーカイブを公開' => ['publish', 'archived'],
            '下書きをアーカイブ' => ['archive', 'draft'],
            'アーカイブをアーカイブ' => ['archive', 'archived'],
            '下書きを下書きへ戻す' => ['unarchive', 'draft'],
            '公開中を下書きへ戻す' => ['unarchive', 'published'],
        ];
    }

    #[DataProvider('invalidTransitions')]
    public function test_invalid_transition_is_conflict(string $action, string $from): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['status' => $from]);

        $this->actingAs($admin)
            ->from(route('admin.plans.show', $plan))
            ->post(route("admin.plans.{$action}", $plan))
            ->assertRedirect(route('admin.plans.show', $plan))
            ->assertSessionHas('error');

        $this->assertSame($from, $plan->refresh()->status->value);
    }

    public function test_show_page_shows_only_valid_transition_buttons(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.plans.show', Plan::factory()->draft()->create()))
            ->assertSee('公開する')
            ->assertDontSee('下書きへ戻す')
            ->assertSee('このプランを削除しますか');

        $this->actingAs($admin)
            ->get(route('admin.plans.show', Plan::factory()->published()->create()))
            ->assertSee('アーカイブ')
            ->assertDontSee('公開する')
            ->assertDontSee('このプランを削除しますか');

        $this->actingAs($admin)
            ->get(route('admin.plans.show', Plan::factory()->archived()->create()))
            ->assertSee('下書きへ戻す')
            ->assertDontSee('公開する')
            ->assertDontSee('このプランを削除しますか');
    }

    public function test_archive_keeps_users_plan_reference(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();

        $this->actingAs($admin)->post(route('admin.plans.archive', $plan))->assertRedirect();

        $this->assertSame(PlanStatus::Archived, $plan->refresh()->status);
        $this->assertSame($plan->id, $student->refresh()->plan_id);
        $this->assertSame(0, Plan::query()->published()->count());
    }
}
