<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 面談パックの詳細 / 新規作成 / 編集 / 削除と入力検証を検証する。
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
            'name' => '5 回パック',
            'description' => '本試験前にまとめて相談したい方向け。',
            'meeting_count' => 5,
            'price' => 12000,
            'stripe_price_id' => 'price_123',
            'sort_order' => 20,
        ], $overrides);
    }

    public function test_admin_can_view_detail_with_meta(): void
    {
        $admin = User::factory()->admin()->create(['name' => '運営 太郎']);
        $plan = MeetingPack::factory()->published()->create([
            'name' => '10 回パック',
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', $plan))
            ->assertOk()
            ->assertSee('10 回パック')
            ->assertSee('運営 太郎')
            ->assertSee('この SKU の購入はまだありません。');
    }

    public function test_admin_can_create_pack_as_draft(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.meeting-packs.create'))->assertOk();

        $response = $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput(['status' => 'published']));

        $plan = MeetingPack::query()->sole();
        $response->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Draft, $plan->status);
        $this->assertSame('5 回パック', $plan->name);
        $this->assertSame(5, $plan->meeting_count);
        $this->assertSame(12000, $plan->price);
        $this->assertSame('price_123', $plan->stripe_price_id);
        $this->assertSame(20, $plan->sort_order);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_optional_fields_can_be_omitted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput([
                'description' => '',
                'stripe_price_id' => '',
                'sort_order' => '',
            ]))
            ->assertSessionHasNoErrors();

        $plan = MeetingPack::query()->sole();
        $this->assertNull($plan->description);
        $this->assertNull($plan->stripe_price_id);
        $this->assertSame(0, $plan->sort_order);
    }

    public function test_required_fields(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), [])
            ->assertSessionHasErrors(['name', 'meeting_count', 'price'])
            ->assertSessionDoesntHaveErrors(['description', 'stripe_price_id', 'sort_order']);

        $this->assertDatabaseCount('meeting_packs', 0);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function invalidValues(): array
    {
        return [
            'name 101 文字' => ['name', str_repeat('あ', 101)],
            'description 2001 文字' => ['description', str_repeat('あ', 2001)],
            'meeting_count 0' => ['meeting_count', 0],
            'meeting_count 101' => ['meeting_count', 101],
            'meeting_count 小数' => ['meeting_count', 1.5],
            'meeting_count 文字' => ['meeting_count', 'abc'],
            'price マイナス' => ['price', -1],
            'price 1,000,001' => ['price', 1000001],
            'stripe_price_id 256 文字' => ['stripe_price_id', str_repeat('a', 256)],
            'sort_order マイナス' => ['sort_order', -1],
            'sort_order DB の型の上限超え' => ['sort_order', 4294967296],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_out_of_range_values(string $field, mixed $value): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput([$field => $value]))
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('meeting_packs', 0);
    }

    public function test_accepts_boundary_values(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput([
                'name' => str_repeat('あ', 100),
                'description' => str_repeat('あ', 2000),
                'meeting_count' => 100,
                'price' => 0,
                'stripe_price_id' => str_repeat('a', 255),
                'sort_order' => 0,
            ]))
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput(['meeting_count' => 1, 'price' => 1000000]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('meeting_packs', 2);
    }

    public function test_sort_order_accepts_up_to_database_limit_on_store_and_update(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), $this->validInput(['sort_order' => 10000]))
            ->assertSessionHasNoErrors();

        $plan = MeetingPack::query()->sole();
        $this->assertSame(10000, $plan->sort_order);

        $this->actingAs($admin)
            ->patch(route('admin.meeting-packs.update', $plan), $this->validInput(['sort_order' => 4294967295]))
            ->assertSessionHasNoErrors();

        $this->assertSame(4294967295, $plan->refresh()->sort_order);
    }

    public function test_admin_can_update_basic_info_without_changing_status(): void
    {
        $creator = User::factory()->admin()->create();
        $editor = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->published()->create([
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $creator->id,
        ]);

        $this->actingAs($editor)->get(route('admin.meeting-packs.edit', $plan))->assertOk();

        $this->actingAs($editor)
            ->patch(route('admin.meeting-packs.update', $plan), $this->validInput([
                'name' => '5 回パック(改定)',
                'price' => 13000,
                'status' => 'draft',
            ]))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));

        $plan->refresh();
        $this->assertSame('5 回パック(改定)', $plan->name);
        $this->assertSame(13000, $plan->price);
        $this->assertSame(MeetingPackStatus::Published, $plan->status);
        $this->assertSame($creator->id, $plan->created_by_user_id);
        $this->assertSame($editor->id, $plan->updated_by_user_id);
    }

    public function test_update_validates_input(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->create(['name' => '元の名前']);

        $this->actingAs($admin)
            ->patch(route('admin.meeting-packs.update', $plan), $this->validInput(['name' => '', 'price' => -1]))
            ->assertSessionHasErrors(['name', 'price']);

        $this->assertSame('元の名前', $plan->refresh()->name);
    }

    public function test_draft_and_archived_packs_can_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = MeetingPack::factory()->draft()->create();
        $archived = MeetingPack::factory()->archived()->create();

        foreach ([$draft, $archived] as $plan) {
            $this->actingAs($admin)
                ->delete(route('admin.meeting-packs.destroy', $plan))
                ->assertRedirect(route('admin.meeting-packs.index'))
                ->assertSessionHas('success');

            $this->assertDatabaseMissing('meeting_packs', ['id' => $plan->id]);
        }
    }

    public function test_published_pack_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->published()->create();

        $this->actingAs($admin)
            ->from(route('admin.meeting-packs.show', $plan))
            ->delete(route('admin.meeting-packs.destroy', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('meeting_packs', ['id' => $plan->id]);
    }

    public function test_unknown_id_is_not_found(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', ['plan' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']))
            ->assertNotFound();
    }
}
