<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /admin/plans` の一覧・キーワード検索・状態フィルタ・並び順・ページネーション・契約中受講者数を検証する。
 */
class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_plans_in_sort_order(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->published()->create(['name' => '6 ヶ月プラン', 'sort_order' => 30]);
        Plan::factory()->published()->create(['name' => '1 ヶ月プラン', 'sort_order' => 10]);
        Plan::factory()->draft()->create(['name' => '3 ヶ月プラン', 'sort_order' => 20]);

        $this->actingAs($admin)
            ->get(route('admin.plans.index'))
            ->assertOk()
            ->assertSeeInOrder(['1 ヶ月プラン', '3 ヶ月プラン', '6 ヶ月プラン']);
    }

    public function test_filters_by_keyword_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->published()->create(['name' => '公開中の標準プラン']);
        Plan::factory()->draft()->create(['name' => '下書きの新プラン']);
        Plan::factory()->archived()->create(['name' => '終売した旧コース']);

        $this->actingAs($admin)
            ->get(route('admin.plans.index', ['keyword' => 'プラン']))
            ->assertSee('公開中の標準プラン')
            ->assertSee('下書きの新プラン')
            ->assertDontSee('終売した旧コース');

        $this->actingAs($admin)
            ->get(route('admin.plans.index', ['status' => 'archived']))
            ->assertSee('終売した旧コース')
            ->assertDontSee('公開中の標準プラン');

        $this->actingAs($admin)
            ->get(route('admin.plans.index', ['keyword' => 'プラン', 'status' => 'draft']))
            ->assertSee('下書きの新プラン')
            ->assertDontSee('公開中の標準プラン');
    }

    public function test_invalid_status_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.plans.index', ['status' => 'deleted']))
            ->assertSessionHasErrors('status');
    }

    public function test_paginates_by_20(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->count(21)->sequence(fn ($s) => ['sort_order' => $s->index])->create();

        $response = $this->actingAs($admin)->get(route('admin.plans.index'));

        $this->assertSame(21, $response->viewData('plans')->total());
        $this->assertCount(20, $response->viewData('plans')->items());
        $this->assertCount(1, $this->actingAs($admin)->get(route('admin.plans.index', ['page' => 2]))->viewData('plans')->items());
    }

    public function test_users_count_counts_only_contracted_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        User::factory()->student()->inProgress()->withPlan($plan)->count(2)->create();
        User::factory()->student()->invited()->withPlan($plan)->create();
        User::factory()->student()->graduated()->withPlan($plan)->create();
        User::factory()->student()->withdrawn()->withPlan($plan)->create()->delete();

        $response = $this->actingAs($admin)->get(route('admin.plans.index'));

        $response->assertOk()->assertSee('3 名');
        $this->assertSame(3, $response->viewData('plans')->first()->users_count);
    }
}
