<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\User;

/**
 * コーチメモのテスト用ヘルパー。担当コーチ付きの資格に受講登録を作る。
 */
trait EnrollmentNoteTestHelpers
{
    /**
     * 指定コーチを担当にした資格へ、受講生の受講登録(learning)を作る。
     *
     * @param array<int, User> $coaches
     */
    protected function enrollmentAssignedTo(array $coaches, ?User $student = null): Enrollment
    {
        $student ??= User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        foreach ($coaches as $coach) {
            CertificationCoachAssignment::factory()->create([
                'certification_id' => $certification->id,
                'user_id' => $coach->id,
            ]);
        }

        return Enrollment::factory()->for($student)->for($certification)->learning()->create();
    }

    protected function makeCoach(): User
    {
        return User::factory()->coach()->inProgress()->create();
    }

    protected function makeAdmin(): User
    {
        return User::factory()->admin()->inProgress()->create();
    }
}
