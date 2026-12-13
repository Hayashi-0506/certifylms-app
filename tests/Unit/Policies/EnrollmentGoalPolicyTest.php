<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use App\Policies\EnrollmentGoalPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EnrollmentGoalPolicy: 全操作が受講生本人のみに許可されることを検証する。
 */
class EnrollmentGoalPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owner_student_is_allowed(): void
    {
        $policy = new EnrollmentGoalPolicy;
        $owner = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($owner)->learning()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();
        $others = [
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
        ];

        $this->assertTrue($policy->create($owner, $enrollment));
        foreach (['update', 'delete', 'markAchieved', 'unmarkAchieved'] as $ability) {
            $this->assertTrue($policy->{$ability}($owner, $goal), $ability);
        }

        foreach ($others as $user) {
            $this->assertFalse($policy->create($user, $enrollment));
            foreach (['update', 'delete', 'markAchieved', 'unmarkAchieved'] as $ability) {
                $this->assertFalse($policy->{$ability}($user, $goal), $ability);
            }
        }
    }

    public function test_soft_deleted_enrollment_blocks_operations(): void
    {
        $policy = new EnrollmentGoalPolicy;
        $owner = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($owner)->learning()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        // deleting フックで目標が消える前の状態を再現するため、イベントを発火させずに SoftDelete する
        Enrollment::withoutEvents(fn () => $enrollment->delete());

        $this->assertFalse($policy->create($owner, $enrollment->refresh()));
        $this->assertFalse($policy->update($owner, $goal->refresh()));
    }
}
