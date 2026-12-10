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
 * 面談パックの状態遷移(下書き → 公開中 → アーカイブ → 下書き)と、不正な順序の拒否を検証する。
 */
class StatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_lifecycle(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.publish', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan))
            ->assertSessionHas('success');
        $this->assertSame(MeetingPackStatus::Published, $plan->refresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.archive', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Archived, $plan->refresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.unarchive', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Draft, $plan->refresh()->status);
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
        $plan = MeetingPack::factory()->create(['status' => $from]);

        $this->actingAs($admin)
            ->from(route('admin.meeting-packs.show', $plan))
            ->post(route("admin.meeting-packs.{$action}", $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan))
            ->assertSessionHas('error');

        $this->assertSame($from, $plan->refresh()->status->value);
    }

    public function test_show_page_shows_only_valid_transition_buttons(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', MeetingPack::factory()->draft()->create()))
            ->assertSee('公開する')
            ->assertDontSee('下書きへ戻す')
            ->assertSee('削除');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', MeetingPack::factory()->published()->create()))
            ->assertSee('アーカイブ')
            ->assertDontSee('公開する')
            ->assertDontSee('この面談パックを削除しますか');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', MeetingPack::factory()->archived()->create()))
            ->assertSee('下書きへ戻す')
            ->assertDontSee('公開する')
            ->assertSee('この面談パックを削除しますか');
    }
}
