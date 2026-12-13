<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 親の受講登録が削除されたとき、配下の個人目標も連動して削除されることを検証する。
 */
class CascadeDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_unregistering_enrollment_deletes_its_goals(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        $other = Enrollment::factory()->for($student)->learning()->create();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->count(2)->create();
        $kept = EnrollmentGoal::factory()->forEnrollment($other)->create();

        $this->actingAs($student)
            ->delete(route('enrollments.destroy', $enrollment))
            ->assertRedirect(route('enrollments.index'));

        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertSame(0, EnrollmentGoal::query()->where('enrollment_id', $enrollment->id)->count());
        $this->assertDatabaseHas('enrollment_goals', ['id' => $kept->id]);
    }

    public function test_force_deleting_enrollment_deletes_its_goals(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $enrollment->forceDelete();

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }
}
