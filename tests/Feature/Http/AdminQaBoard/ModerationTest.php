<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AdminQaBoard;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 管理者モデレーション(`/admin/qa-board`)を検証する。全資格横断の閲覧と削除のみ許可し、編集・解決マーク代行・回答はできない。
 */
class ModerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_threads_of_all_certifications_including_unpublished(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $archivedThread = QaThread::factory()
            ->forCertification(Certification::factory()->archived()->create())
            ->create(['title' => 'アーカイブ資格の質問']);
        QaThread::factory()->create(['title' => '公開資格の質問']);

        $this->actingAs($admin)
            ->get(route('admin.qa-board.index'))
            ->assertOk()
            ->assertSee('アーカイブ資格の質問')
            ->assertSee('公開資格の質問');

        $this->actingAs($admin)
            ->get(route('admin.qa-board.show', $archivedThread))
            ->assertOk()
            ->assertSee('管理者は閲覧 + モデレーション削除のみ可能');
    }

    public function test_admin_deletes_thread_with_replies_in_two_steps(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->create();

        // 1. 回答が付いている間は管理者でも削除できない(409 → 直前画面へ Flash error)
        $this->actingAs($admin)
            ->from(route('admin.qa-board.show', $thread))
            ->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.show', $thread))
            ->assertSessionHas('error', '回答が付いているスレッドは削除できません。');
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);

        // 2. 回答を削除してからスレッドを削除する
        $this->actingAs($admin)
            ->delete(route('admin.qa-board.replies.destroy', ['thread' => $thread, 'reply' => $reply]))
            ->assertRedirect(route('admin.qa-board.show', $thread));
        $this->actingAs($admin)
            ->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_admin_can_delete_thread_without_replies(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($admin)
            ->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_admin_can_delete_any_reply(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->create();

        $this->actingAs($admin)
            ->delete(route('admin.qa-board.replies.destroy', ['thread' => $thread, 'reply' => $reply]))
            ->assertRedirect(route('admin.qa-board.show', $thread));

        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_admin_cannot_edit_resolve_or_reply(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $thread = QaThread::factory()->create();

        // 公開側ルートは role:student,coach で弾かれる
        $this->actingAs($admin)->patch(route('qa-board.update', $thread), ['title' => 'x', 'body' => 'x'])->assertForbidden();
        $this->actingAs($admin)->post(route('qa-board.resolve', $thread))->assertForbidden();
        $this->actingAs($admin)->post(route('qa-board.replies.store', $thread), ['body' => 'x'])->assertForbidden();

        $this->assertDatabaseCount('qa_replies', 0);
    }

    public function test_non_admin_cannot_access_moderation(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($student)->get(route('admin.qa-board.index'))->assertForbidden();
        $this->actingAs($coach)->get(route('admin.qa-board.index'))->assertForbidden();
        $this->actingAs($student)->delete(route('admin.qa-board.destroy', $thread))->assertForbidden();

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }
}
