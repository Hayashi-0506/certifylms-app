<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /qa-board/{thread}` の閲覧可否と、配下回答の表示を検証する。
 */
class ShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_view_thread_with_replies_in_posted_order(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        QaReply::factory()->forThread($thread)->create(['body' => '2番目の回答', 'created_at' => now()->subHour()]);
        QaReply::factory()->forThread($thread)->create(['body' => '1番目の回答', 'created_at' => now()->subHours(2)]);

        $this->actingAs($student)
            ->get(route('qa-board.show', $thread))
            ->assertOk()
            ->assertSee($thread->title)
            ->assertSeeInOrder(['1番目の回答', '2番目の回答']);
    }

    public function test_student_can_view_thread_of_unenrolled_published_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->forCertification(Certification::factory()->published()->create())->create();

        $this->actingAs($student)->get(route('qa-board.show', $thread))->assertOk();
    }

    public function test_thread_of_unpublished_certification_is_hidden_from_student_and_coach(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $archived = Certification::factory()->archived()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $archived->id, 'user_id' => $coach->id]);
        $thread = QaThread::factory()->forCertification($archived)->create();

        // 公開停止中の資格は資格自体が見えない扱いとし、受講生・コーチとも 404
        $this->actingAs($student)->get(route('qa-board.show', $thread))->assertNotFound();
        $this->actingAs($coach)->get(route('qa-board.show', $thread))->assertNotFound();
        $this->actingAs($student)->post(route('qa-board.replies.store', $thread), ['body' => '回答'])->assertNotFound();
        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), ['body' => '回答'])->assertNotFound();

        $this->assertDatabaseCount('qa_replies', 0);
    }

    public function test_coach_cannot_view_thread_of_unassigned_certification(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($coach)->get(route('qa-board.show', $thread))->assertForbidden();
    }

    public function test_coach_can_view_thread_of_assigned_certification(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $coach->id]);
        $thread = QaThread::factory()->forCertification($cert)->create();

        $this->actingAs($coach)
            ->get(route('qa-board.show', $thread))
            ->assertOk()
            ->assertSee('回答を投稿');
    }
}
