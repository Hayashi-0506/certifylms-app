<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\EnrollmentNoteTestHelpers;
use Tests\TestCase;

/**
 * コーチメモ操作のアクセス制御を検証する。role middleware は無く、EnrollmentNotePolicy だけで拒否される。
 *
 * - 受講生: 本人の受講登録でも全操作 403
 * - コーチ: 担当外の受講登録への追加 403、他コーチ / 管理者のメモの編集・削除 403、担当を外れた後は自分のメモも 403
 * - 親の受講登録が削除済: 追加 404、編集・削除 403
 * - 未ログイン: ログイン画面へ
 * - 入力が不正でも、権限がなければ入力エラーではなく 403(認可がバリデーションより先)
 */
class AccessTest extends TestCase
{
    use EnrollmentNoteTestHelpers, RefreshDatabase;

    public function test_student_is_denied_all_operations_even_on_own_enrollment(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach], $student);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $this->actingAs($student)->post(route('enrollments.notes.store', $enrollment), ['body' => 'x'])->assertForbidden();
        $this->actingAs($student)->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->actingAs($student)->patch(route('enrollment-notes.update', $note), ['body' => 'x'])->assertForbidden();
        $this->actingAs($student)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => $note->body]);
    }

    public function test_coach_cannot_add_note_to_unassigned_enrollment(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$this->makeCoach()]);

        $this->actingAs($coach)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '担当外'])
            ->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 0);
    }

    public function test_unassigned_coach_cannot_modify_notes(): void
    {
        $author = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$author]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($author)->create();
        $unassigned = $this->makeCoach();

        $this->actingAs($unassigned)->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->actingAs($unassigned)->patch(route('enrollment-notes.update', $note), ['body' => '改ざん'])->assertForbidden();
        $this->actingAs($unassigned)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();

        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => $note->body]);
    }

    public function test_authorization_runs_before_validation(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $author = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$author], $student);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($author)->create();

        foreach ([$student, $this->makeCoach()] as $user) {
            $this->actingAs($user)->post(route('enrollments.notes.store', $enrollment), ['body' => ''])->assertForbidden();
            $this->actingAs($user)->patch(route('enrollment-notes.update', $note), ['body' => ''])->assertForbidden();
        }
    }

    public function test_note_routes_do_not_use_role_middleware(): void
    {
        foreach (['enrollments.notes.store', 'enrollment-notes.edit', 'enrollment-notes.update', 'enrollment-notes.destroy'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('auth', $middleware);
            $this->assertEmpty(preg_grep('/^role:/', $middleware), "{$name} の認可は Policy で完結させる");
        }
    }

    public function test_coach_cannot_modify_notes_written_by_others(): void
    {
        $coach = $this->makeCoach();
        $otherCoach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach, $otherCoach]);
        $notes = [
            EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($otherCoach)->create(),
            EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($admin)->create(),
        ];

        foreach ($notes as $note) {
            $this->actingAs($coach)->get(route('enrollment-notes.edit', $note))->assertForbidden();
            $this->actingAs($coach)->patch(route('enrollment-notes.update', $note), ['body' => '改ざん'])->assertForbidden();
            $this->actingAs($coach)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();
            $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => $note->body]);
        }
    }

    public function test_coach_loses_access_to_own_note_after_unassignment(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        CertificationCoachAssignment::query()
            ->where('certification_id', $enrollment->certification_id)
            ->where('user_id', $coach->id)
            ->update(['unassigned_at' => now()]);

        $this->actingAs($coach)->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->actingAs($coach)->patch(route('enrollment-notes.update', $note), ['body' => 'x'])->assertForbidden();
        $this->actingAs($coach)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();
    }

    public function test_soft_deleted_enrollment_blocks_note_operations(): void
    {
        $coach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $enrollment->delete();

        foreach ([$coach, $admin] as $user) {
            $this->actingAs($user)->post(route('enrollments.notes.store', $enrollment), ['body' => 'x'])->assertNotFound();
            $this->actingAs($user)->get(route('enrollment-notes.edit', $note))->assertForbidden();
            $this->actingAs($user)->patch(route('enrollment-notes.update', $note), ['body' => 'x'])->assertForbidden();
            $this->actingAs($user)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();
        }

        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id]);
    }

    public function test_force_deleting_enrollment_deletes_its_notes(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->create();

        $enrollment->forceDelete();

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $note = EnrollmentNote::factory()->create();

        $this->post(route('enrollments.notes.store', $note->enrollment_id), ['body' => 'x'])->assertRedirect(route('login'));
        $this->get(route('enrollment-notes.edit', $note))->assertRedirect(route('login'));
        $this->patch(route('enrollment-notes.update', $note), ['body' => 'x'])->assertRedirect(route('login'));
        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect(route('login'));
    }
}
