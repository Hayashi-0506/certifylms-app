<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 回答の投稿 / 編集 / 削除を検証する。
 */
class CrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_reply_to_any_published_thread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($student)
            ->post(route('qa-board.replies.store', $thread), ['body' => '過去問で確認しました'])
            ->assertRedirect();

        $this->assertDatabaseHas('qa_replies', [
            'qa_thread_id' => $thread->id,
            'user_id' => $student->id,
            'body' => '過去問で確認しました',
        ]);
    }

    public function test_assigned_coach_can_reply(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $coach->id]);
        $thread = QaThread::factory()->forCertification($cert)->create();

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $thread), ['body' => 'コーチの回答'])
            ->assertRedirect();

        $this->assertDatabaseHas('qa_replies', ['qa_thread_id' => $thread->id, 'user_id' => $coach->id]);
    }

    #[DataProvider('blankTextProvider')]
    public function test_reply_rejects_blank_only_body(string $blank): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->byUser($student)->create(['body' => '元の回答']);

        $this->actingAs($student)
            ->post(route('qa-board.replies.store', $thread), ['body' => $blank])
            ->assertSessionHasErrors('body');
        $this->actingAs($student)
            ->patch(route('qa-board.replies.update', ['thread' => $thread, 'reply' => $reply]), ['body' => $blank])
            ->assertSessionHasErrors('body');

        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertSame('元の回答', $reply->refresh()->body);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankTextProvider(): array
    {
        return [
            '全角空白のみ' => ['　　'],
            '半角空白のみ' => ['   '],
            '全角・半角・改行の混在' => [" 　\n　 "],
        ];
    }

    public function test_unassigned_coach_cannot_reply(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $thread), ['body' => '担当外'])
            ->assertForbidden();

        $this->assertDatabaseCount('qa_replies', 0);
    }

    public function test_reply_body_is_required_and_limited(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($student)
            ->post(route('qa-board.replies.store', $thread), ['body' => ''])
            ->assertSessionHasErrors('body');
        $this->actingAs($student)
            ->post(route('qa-board.replies.store', $thread), ['body' => str_repeat('あ', 5001)])
            ->assertSessionHasErrors('body');
    }

    public function test_author_can_edit_update_and_delete_own_reply(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->byUser($student)->create();

        $this->actingAs($student)
            ->get(route('qa-board.replies.edit', ['thread' => $thread, 'reply' => $reply]))
            ->assertOk();

        $this->actingAs($student)
            ->patch(route('qa-board.replies.update', ['thread' => $thread, 'reply' => $reply]), ['body' => '修正後'])
            ->assertRedirect();
        $this->assertSame('修正後', $reply->refresh()->body);

        $this->actingAs($student)
            ->delete(route('qa-board.replies.destroy', ['thread' => $thread, 'reply' => $reply]))
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_other_user_cannot_edit_or_delete_reply(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->create(['body' => '元の回答']);
        $params = ['thread' => $thread, 'reply' => $reply];

        $this->actingAs($other)->get(route('qa-board.replies.edit', $params))->assertForbidden();
        $this->actingAs($other)->patch(route('qa-board.replies.update', $params), ['body' => '改ざん'])->assertForbidden();
        $this->actingAs($other)->delete(route('qa-board.replies.destroy', $params))->assertForbidden();

        $this->assertSame('元の回答', $reply->refresh()->body);
    }

    public function test_reply_of_another_thread_is_not_found(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $otherThreadReply = QaReply::factory()->byUser($student)->create();

        $this->actingAs($student)
            ->get(route('qa-board.replies.edit', ['thread' => $thread, 'reply' => $otherThreadReply]))
            ->assertNotFound();
    }
}
