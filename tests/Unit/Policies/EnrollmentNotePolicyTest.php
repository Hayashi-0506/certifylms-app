<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\EnrollmentNote;
use App\Models\User;
use App\Policies\EnrollmentNotePolicy;
use App\Policies\EnrollmentPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\EnrollmentNoteTestHelpers;
use Tests\TestCase;

/**
 * EnrollmentNotePolicy: 閲覧・追加は担当コーチ / 管理者、編集・削除は作成者(担当コーチ) / 管理者のみに許可されることを検証する。
 */
class EnrollmentNotePolicyTest extends TestCase
{
    use EnrollmentNoteTestHelpers, RefreshDatabase;

    private function policy(): EnrollmentNotePolicy
    {
        return new EnrollmentNotePolicy(new EnrollmentPolicy);
    }

    public function test_view_and_create_are_limited_to_assigned_coach_and_admin(): void
    {
        $student = User::factory()->student()->create();
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach], $student);

        foreach (['viewAny', 'create'] as $ability) {
            $this->assertTrue($this->policy()->{$ability}($coach, $enrollment), $ability);
            $this->assertTrue($this->policy()->{$ability}($this->makeAdmin(), $enrollment), $ability);
            $this->assertFalse($this->policy()->{$ability}($student, $enrollment), $ability.' 受講生本人');
            $this->assertFalse($this->policy()->{$ability}($this->makeCoach(), $enrollment), $ability.' 担当外コーチ');
        }
    }

    public function test_update_and_delete_are_limited_to_author_and_admin(): void
    {
        $student = User::factory()->student()->create();
        $author = $this->makeCoach();
        $colleague = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$author, $colleague], $student);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($author)->create();

        foreach (['update', 'delete'] as $ability) {
            $this->assertTrue($this->policy()->{$ability}($author, $note), $ability);
            $this->assertTrue($this->policy()->{$ability}($this->makeAdmin(), $note), $ability);
            $this->assertFalse($this->policy()->{$ability}($colleague, $note), $ability.' 他コーチ');
            $this->assertFalse($this->policy()->{$ability}($student, $note), $ability.' 受講生本人');
        }
    }

    public function test_note_without_author_can_be_managed_only_by_admin(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->create(['author_id' => null]);

        $this->assertFalse($this->policy()->update($coach, $note));
        $this->assertTrue($this->policy()->update($this->makeAdmin(), $note));
    }

    public function test_soft_deleted_enrollment_blocks_everything(): void
    {
        $coach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $enrollment->delete();
        $enrollment->refresh();
        $note->refresh();

        foreach ([$coach, $admin] as $user) {
            $this->assertFalse($this->policy()->viewAny($user, $enrollment));
            $this->assertFalse($this->policy()->create($user, $enrollment));
            $this->assertFalse($this->policy()->update($user, $note));
            $this->assertFalse($this->policy()->delete($user, $note));
        }
    }
}
