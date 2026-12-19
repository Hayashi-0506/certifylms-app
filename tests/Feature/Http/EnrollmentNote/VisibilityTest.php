<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\EnrollmentNoteTestHelpers;
use Tests\TestCase;

/**
 * 受講登録詳細画面(enrollments.show)に組み込まれたコーチメモ一覧の閲覧範囲と操作の出し分けを検証する。
 *
 * - 担当コーチ: 全メモを新しい順に閲覧 + 追加フォーム。編集 / 削除は自分のメモだけ
 * - 管理者: 全メモを閲覧 + 追加フォーム + 全メモの編集 / 削除
 * - 受講生本人: セクション自体が出ない
 * - 担当外コーチ: 受講登録詳細自体が 403
 * - 削除済の受講登録: 管理者が開いてもメモは出ない
 */
class VisibilityTest extends TestCase
{
    use EnrollmentNoteTestHelpers, RefreshDatabase;

    /**
     * @return array{0: User, 1: User, 2: User, 3: User, 4: Enrollment, 5: EnrollmentNote, 6: EnrollmentNote, 7: EnrollmentNote}
     */
    private function scenario(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = $this->makeCoach();
        $otherCoach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach, $otherCoach], $student);

        $own = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)
            ->create(['body' => '自分のメモ', 'created_at' => now()->subDays(3)]);
        $others = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($otherCoach)
            ->create(['body' => '他コーチのメモ', 'created_at' => now()->subDays(2)]);
        $admins = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($admin)
            ->create(['body' => '管理者のメモ', 'created_at' => now()->subDay()]);

        return [$student, $coach, $otherCoach, $admin, $enrollment, $own, $others, $admins];
    }

    public function test_assigned_coach_sees_all_notes_but_actions_only_on_own(): void
    {
        [, $coach, , , $enrollment, $own, $others, $admins] = $this->scenario();

        $this->actingAs($coach)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('コーチメモ')
            ->assertSee(route('enrollments.notes.store', $enrollment), false)
            ->assertSeeInOrder(['管理者のメモ', '他コーチのメモ', '自分のメモ'])
            ->assertSee(route('enrollment-notes.edit', $own), false)
            ->assertSee(route('enrollment-notes.destroy', $own), false)
            ->assertDontSee(route('enrollment-notes.edit', $others), false)
            ->assertDontSee(route('enrollment-notes.destroy', $others), false)
            ->assertDontSee(route('enrollment-notes.edit', $admins), false)
            ->assertDontSee(route('enrollment-notes.destroy', $admins), false);
    }

    public function test_admin_sees_all_notes_with_actions(): void
    {
        [, , , $admin, $enrollment, $own, $others, $admins] = $this->scenario();

        $response = $this->actingAs($admin)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee(route('enrollments.notes.store', $enrollment), false);

        foreach ([$own, $others, $admins] as $note) {
            $response->assertSee(route('enrollment-notes.edit', $note), false)
                ->assertSee(route('enrollment-notes.destroy', $note), false);
        }
    }

    public function test_student_never_sees_note_section(): void
    {
        [$student, , , , $enrollment] = $this->scenario();

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee('コーチメモ')
            ->assertDontSee('自分のメモ')
            ->assertDontSee('他コーチのメモ')
            ->assertDontSee('管理者のメモ')
            ->assertDontSee(route('enrollments.notes.store', $enrollment), false);
    }

    public function test_unassigned_coach_cannot_open_enrollment(): void
    {
        [, , , , $enrollment] = $this->scenario();

        $this->actingAs($this->makeCoach())
            ->get(route('enrollments.show', $enrollment))
            ->assertForbidden();
    }

    public function test_empty_message_is_shown_when_no_notes(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);

        $this->actingAs($coach)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('まだメモがありません。');
    }

    public function test_notes_of_soft_deleted_enrollment_are_excluded(): void
    {
        [, , , $admin, $enrollment] = $this->scenario();

        $enrollment->delete();

        $this->actingAs($admin)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee('自分のメモ')
            ->assertDontSee('他コーチのメモ')
            ->assertDontSee('管理者のメモ');
    }
}
