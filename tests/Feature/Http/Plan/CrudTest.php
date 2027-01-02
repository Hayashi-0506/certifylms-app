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
 * プランの詳細 / 新規作成 / 編集と入力検証を検証する(削除は DeleteTest)。
 */
class CrudTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'name' => '3 ヶ月プラン 12 回',
            'description' => '標準的な学習期間。',
            'duration_days' => 90,
            'default_meeting_quota' => 12,
            'sort_order' => 20,
        ], $overrides);
    }

    public function test_admin_can_view_detail_with_contracted_users_and_meta(): void
    {
        $admin = User::factory()->admin()->create(['name' => '運営 太郎']);
        $plan = Plan::factory()->published()->create([
            'name' => '1 ヶ月プラン',
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);
        User::factory()->student()->inProgress()->withPlan($plan)->create(['name' => '受講中 花子']);
        User::factory()->student()->graduated()->withPlan($plan)->create(['name' => '卒業済 次郎']);

        $this->actingAs($admin)
            ->get(route('admin.plans.show', $plan))
            ->assertOk()
            ->assertSee('1 ヶ月プラン')
            ->assertSee('受講中 花子')
            ->assertDontSee('卒業済 次郎')
            ->assertSee('運営 太郎');
    }

    public function test_detail_shows_empty_message_without_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)
            ->get(route('admin.plans.show', $plan))
            ->assertSee('このプランを受講中のユーザーはまだいません。');
    }

    public function test_admin_can_create_plan_as_draft(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.plans.create'))->assertOk();

        $response = $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput(['status' => 'published']));

        $plan = Plan::query()->sole();
        $response->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Draft, $plan->status);
        $this->assertSame(90, $plan->duration_days);
        $this->assertSame(12, $plan->default_meeting_quota);
        $this->assertSame(20, $plan->sort_order);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_optional_fields_can_be_omitted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput(['description' => '', 'sort_order' => '']))
            ->assertSessionHasNoErrors();

        $plan = Plan::query()->sole();
        $this->assertNull($plan->description);
        $this->assertSame(0, $plan->sort_order);
    }

    public function test_required_fields(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), [])
            ->assertSessionHasErrors(['name', 'duration_days', 'default_meeting_quota'])
            ->assertSessionDoesntHaveErrors(['description', 'sort_order']);

        $this->assertDatabaseCount('plans', 0);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function invalidValues(): array
    {
        return [
            'name 101 文字' => ['name', str_repeat('あ', 101)],
            'description 2001 文字' => ['description', str_repeat('あ', 2001)],
            'duration_days 0' => ['duration_days', 0],
            'duration_days 3651' => ['duration_days', 3651],
            'duration_days 小数' => ['duration_days', 30.5],
            'duration_days 文字' => ['duration_days', 'abc'],
            'default_meeting_quota マイナス' => ['default_meeting_quota', -1],
            'default_meeting_quota 1001' => ['default_meeting_quota', 1001],
            'sort_order マイナス' => ['sort_order', -1],
            'sort_order DB の型の上限超え' => ['sort_order', 4294967296],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_out_of_range_values(string $field, mixed $value): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput([$field => $value]))
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('plans', 0);
    }

    public function test_accepts_boundary_values(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput([
                'name' => str_repeat('あ', 100),
                'description' => str_repeat('あ', 2000),
                'duration_days' => 3650,
                'default_meeting_quota' => 0,
                'sort_order' => 0,
            ]))
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput(['duration_days' => 1, 'default_meeting_quota' => 1000]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('plans', 2);
    }

    public function test_sort_order_accepts_up_to_database_limit_on_store_and_update(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.plans.store'), $this->validInput(['sort_order' => 10000]))
            ->assertSessionHasNoErrors();

        $plan = Plan::query()->sole();
        $this->assertSame(10000, $plan->sort_order);

        $this->actingAs($admin)
            ->put(route('admin.plans.update', $plan), $this->validInput(['sort_order' => 4294967295]))
            ->assertSessionHasNoErrors();

        $this->assertSame(4294967295, $plan->refresh()->sort_order);
    }

    public function test_admin_can_update_basic_info_with_put_without_changing_status(): void
    {
        $creator = User::factory()->admin()->create();
        $editor = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create([
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $creator->id,
        ]);
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $originalExpiresAt = $student->plan_expires_at->toDateTimeString();

        $this->actingAs($editor)->get(route('admin.plans.edit', $plan))->assertOk();

        $this->actingAs($editor)
            ->put(route('admin.plans.update', $plan), $this->validInput([
                'name' => '3 ヶ月プラン(改定)',
                'duration_days' => 120,
                'status' => 'draft',
            ]))
            ->assertRedirect(route('admin.plans.show', $plan));

        $plan->refresh();
        $this->assertSame('3 ヶ月プラン(改定)', $plan->name);
        $this->assertSame(120, $plan->duration_days);
        $this->assertSame(PlanStatus::Published, $plan->status);
        $this->assertSame($creator->id, $plan->created_by_user_id);
        $this->assertSame($editor->id, $plan->updated_by_user_id);
        // 受講中ユーザーの期限には遡って反映しない
        $this->assertSame($originalExpiresAt, $student->refresh()->plan_expires_at->toDateTimeString());
    }

    public function test_update_validates_input(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['name' => '元の名前']);

        $this->actingAs($admin)
            ->put(route('admin.plans.update', $plan), $this->validInput(['name' => '', 'duration_days' => 0]))
            ->assertSessionHasErrors(['name', 'duration_days']);

        $this->assertSame('元の名前', $plan->refresh()->name);
    }

    public function test_unknown_id_is_not_found(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.plans.show', ['plan' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']))
            ->assertNotFound();
    }
}
