<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `POST /qa-board/{thread}/resolve|unresolve`(投稿者本人のみ)を検証する。
 */
class ResolveTest extends TestCase
{
    use RefreshDatabase;

    public function test_author_can_resolve_and_unresolve(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->open()->create();

        $this->actingAs($student)
            ->post(route('qa-board.resolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread));

        $thread->refresh();
        $this->assertSame(QaThreadStatus::Resolved, $thread->status);
        $this->assertNotNull($thread->resolved_at);

        $this->actingAs($student)
            ->post(route('qa-board.unresolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread));

        $thread->refresh();
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
    }

    public function test_resolving_already_resolved_thread_is_conflict(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->resolved()->create();

        $this->actingAs($student)
            ->from(route('qa-board.show', $thread))
            ->post(route('qa-board.resolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('error');
    }

    public function test_non_author_cannot_resolve(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $coach->id]);
        $thread = QaThread::factory()->forCertification($cert)->open()->create();

        $this->actingAs($other)->post(route('qa-board.resolve', $thread))->assertForbidden();
        $this->actingAs($coach)->post(route('qa-board.resolve', $thread))->assertForbidden();

        $this->assertSame(QaThreadStatus::Open, $thread->refresh()->status);
    }
}
