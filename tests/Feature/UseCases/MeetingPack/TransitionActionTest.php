<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Exceptions\MeetingPack\MeetingPackInvalidTransitionException;
use App\Exceptions\MeetingPack\MeetingPackNotDeletableException;
use App\Models\MeetingPack;
use App\Models\User;
use App\UseCases\MeetingPack\ArchiveAction;
use App\UseCases\MeetingPack\DestroyAction;
use App\UseCases\MeetingPack\PublishAction;
use App\UseCases\MeetingPack\UnarchiveAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 状態遷移 Action と削除ガードのドメインルールを検証する。
 */
class TransitionActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_archive_unarchive_record_updated_by(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->draft()->create();

        $plan = app(PublishAction::class)($plan, $admin);
        $this->assertSame(MeetingPackStatus::Published, $plan->status);
        $this->assertSame($admin->id, $plan->updated_by_user_id);

        $plan = app(ArchiveAction::class)($plan, $admin);
        $this->assertSame(MeetingPackStatus::Archived, $plan->status);

        $plan = app(UnarchiveAction::class)($plan, $admin);
        $this->assertSame(MeetingPackStatus::Draft, $plan->status);
    }

    public function test_publish_rejects_non_draft(): void
    {
        $this->expectException(MeetingPackInvalidTransitionException::class);

        app(PublishAction::class)(MeetingPack::factory()->archived()->create(), User::factory()->admin()->create());
    }

    public function test_archive_rejects_non_published(): void
    {
        $this->expectException(MeetingPackInvalidTransitionException::class);

        app(ArchiveAction::class)(MeetingPack::factory()->draft()->create(), User::factory()->admin()->create());
    }

    public function test_unarchive_rejects_non_archived(): void
    {
        $this->expectException(MeetingPackInvalidTransitionException::class);

        app(UnarchiveAction::class)(MeetingPack::factory()->published()->create(), User::factory()->admin()->create());
    }

    public function test_destroy_rejects_published(): void
    {
        $plan = MeetingPack::factory()->published()->create();

        try {
            app(DestroyAction::class)($plan);
            $this->fail('公開中の面談パックが削除できてしまいました。');
        } catch (MeetingPackNotDeletableException) {
            $this->assertDatabaseHas('meeting_packs', ['id' => $plan->id]);
        }
    }
}
