<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 達成マーク(POST /enrollment-goals/{goal}/achieve)と達成解除(DELETE 同)を検証する。
 */
class AchieveTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_mark_and_unmark_achieved(): void
    {
        $this->travelTo(now()->startOfMinute());
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($student)
            ->post(route('enrollment-goals.markAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', '目標を達成済にしました。');
        $this->assertTrue($goal->refresh()->achieved_at->equalTo(now()));

        $this->actingAs($student)
            ->delete(route('enrollment-goals.unmarkAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', '目標を未達成に戻しました。');
        $this->assertNull($goal->refresh()->achieved_at);
    }

    public function test_double_submit_is_conflict(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        $achieved = EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->create();
        $open = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($student)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollment-goals.markAchieved', $achieved))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('error', 'この目標はすでに達成済です。');

        $this->actingAs($student)
            ->from(route('enrollments.show', $enrollment))
            ->delete(route('enrollment-goals.unmarkAchieved', $open))
            ->assertSessionHas('error', 'この目標はまだ達成されていません。');
    }

    public function test_non_owner_cannot_mark(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment(Enrollment::factory()->for($owner)->learning()->create())->create();
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)->post(route('enrollment-goals.markAchieved', $goal))->assertForbidden();
        $this->actingAs($other)->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertForbidden();

        $this->assertNull($goal->refresh()->achieved_at);
    }
}
