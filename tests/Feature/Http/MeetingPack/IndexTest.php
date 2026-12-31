<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /admin/meeting-packs` の一覧・キーワード検索・状態フィルタ・並び順・ページネーションを検証する。
 */
class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_published_packs_first_then_by_sort_order(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->draft()->create(['name' => '下書き C', 'sort_order' => 3]);
        MeetingPack::factory()->archived()->create(['name' => 'アーカイブ B', 'sort_order' => 2]);
        MeetingPack::factory()->draft()->create(['name' => '下書き A', 'sort_order' => 1]);
        MeetingPack::factory()->published()->create(['name' => '公開中 E', 'sort_order' => 30]);
        MeetingPack::factory()->published()->create(['name' => '公開中 D', 'sort_order' => 10]);

        $response = $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index'))
            ->assertOk();

        $this->assertSame(
            ['公開中 D', '公開中 E', '下書き A', 'アーカイブ B', '下書き C'],
            $response->viewData('plans')->pluck('name')->all(),
        );
    }

    public function test_published_pack_comes_to_first_page_even_with_large_sort_order(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->draft()->count(20)->create(['sort_order' => 0]);
        $published = MeetingPack::factory()->published()->create(['sort_order' => 99999]);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index'));

        $this->assertTrue($response->viewData('plans')->first()->is($published));
    }

    public function test_filters_by_keyword_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->published()->create(['name' => '公開中の5回パック']);
        MeetingPack::factory()->draft()->create(['name' => '下書きの3回パック']);
        MeetingPack::factory()->archived()->create(['name' => '終売したお試しプラン']);

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['keyword' => 'パック']))
            ->assertSee('公開中の5回パック')
            ->assertSee('下書きの3回パック')
            ->assertDontSee('終売したお試しプラン');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['status' => 'archived']))
            ->assertSee('終売したお試しプラン')
            ->assertDontSee('公開中の5回パック')
            ->assertDontSee('下書きの3回パック');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['keyword' => 'パック', 'status' => 'draft']))
            ->assertSee('下書きの3回パック')
            ->assertDontSee('公開中の5回パック');
    }

    public function test_invalid_status_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['status' => 'deleted']))
            ->assertSessionHasErrors('status');
    }

    public function test_paginates_by_20(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->count(21)->sequence(fn ($s) => ['sort_order' => $s->index])->create();

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index'));

        $response->assertOk();
        $this->assertSame(21, $response->viewData('plans')->total());
        $this->assertCount(20, $response->viewData('plans')->items());

        $page2 = $this->actingAs($admin)->get(route('admin.meeting-packs.index', ['page' => 2]));
        $this->assertCount(1, $page2->viewData('plans')->items());
    }
}
