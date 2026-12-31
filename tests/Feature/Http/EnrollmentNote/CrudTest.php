<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\EnrollmentNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EnrollmentNoteTestHelpers;
use Tests\TestCase;

/**
 * コーチメモの追加 / 編集 / 削除(担当コーチ・管理者)と入力検証を検証する。
 */
class CrudTest extends TestCase
{
    use EnrollmentNoteTestHelpers, RefreshDatabase;

    public function test_assigned_coach_can_add_note(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);

        $this->actingAs($coach)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), [
                'body' => "最近 chat の応答が遅れている。\n次回面談で確認する。",
                'author_id' => $this->makeAdmin()->id,
            ])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', 'メモを追加しました。');

        $note = EnrollmentNote::query()->sole();
        $this->assertSame($enrollment->id, $note->enrollment_id);
        $this->assertSame($coach->id, $note->author_id, '作成者は操作者になる(author_id を送っても無視)');
        $this->assertSame("最近 chat の応答が遅れている。\n次回面談で確認する。", $note->body);
    }

    public function test_admin_can_add_note_to_any_enrollment(): void
    {
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([]);

        $this->actingAs($admin)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '運営メモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_notes', [
            'enrollment_id' => $enrollment->id,
            'author_id' => $admin->id,
            'body' => '運営メモ',
        ]);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidBodies(): array
    {
        return [
            '未入力' => ['', 'メモ本文 を入力してください。'],
            '2001 文字' => [str_repeat('あ', 2001), 'メモ本文 は 2000 文字以内で入力してください。'],
            '配列' => [['a'], 'メモ本文 は文字列で指定してください。'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_invalid_body_on_store(mixed $body, string $message): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);

        $this->actingAs($coach)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), ['body' => $body])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHasErrors(['body' => $message]);

        $this->assertDatabaseCount('enrollment_notes', 0);
    }

    public function test_accepts_2000_characters(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);

        $this->actingAs($coach)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => str_repeat('あ', 2000)])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('enrollment_notes', 1);
    }

    public function test_author_coach_can_open_edit_page_and_update(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create(['body' => '更新前']);

        $this->actingAs($coach)
            ->get(route('enrollment-notes.edit', $note))
            ->assertOk()
            ->assertSee('コーチメモを編集')
            ->assertSee('更新前')
            ->assertSee(route('enrollment-notes.update', $note), false);

        $this->actingAs($coach)
            ->from(route('enrollment-notes.edit', $note))
            ->patch(route('enrollment-notes.update', $note), ['body' => '更新後'])
            ->assertRedirect(route('enrollment-notes.edit', $note))
            ->assertSessionHas('success', 'メモを更新しました。');

        $this->assertSame('更新後', $note->refresh()->body);

        // 戻り先の編集ページで、更新後の本文と完了メッセージを確認できる
        $this->actingAs($coach)
            ->get(route('enrollment-notes.edit', $note))
            ->assertOk()
            ->assertSee('メモを更新しました。')
            ->assertSee('更新後');
    }

    public function test_update_rejects_invalid_body(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create(['body' => '更新前']);

        $this->actingAs($coach)
            ->from(route('enrollment-notes.edit', $note))
            ->patch(route('enrollment-notes.update', $note), ['body' => ''])
            ->assertRedirect(route('enrollment-notes.edit', $note))
            ->assertSessionHasErrors(['body' => 'メモ本文 を入力してください。']);

        $this->assertSame('更新前', $note->refresh()->body);
    }

    public function test_admin_can_update_other_authors_note_without_changing_author(): void
    {
        $coach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $this->actingAs($admin)
            ->get(route('enrollment-notes.edit', $note))
            ->assertOk();

        $this->actingAs($admin)
            ->from(route('enrollment-notes.edit', $note))
            ->patch(route('enrollment-notes.update', $note), ['body' => '不適切な記述を是正'])
            ->assertRedirect(route('enrollment-notes.edit', $note));

        $note->refresh();
        $this->assertSame('不適切な記述を是正', $note->body);
        $this->assertSame($coach->id, $note->author_id, '管理者が編集しても作成者は変わらない');
    }

    public function test_author_coach_can_delete_own_note(): void
    {
        $coach = $this->makeCoach();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $this->actingAs($coach)
            ->from(route('enrollments.show', $enrollment))
            ->delete(route('enrollment-notes.destroy', $note))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', 'メモを削除しました。');

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_admin_can_delete_any_note(): void
    {
        $coach = $this->makeCoach();
        $admin = $this->makeAdmin();
        $enrollment = $this->enrollmentAssignedTo([$coach]);
        $note = EnrollmentNote::factory()->forEnrollment($enrollment)->byAuthor($coach)->create();

        $this->actingAs($admin)
            ->from(route('enrollments.show', $enrollment))
            ->delete(route('enrollment-notes.destroy', $note))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }
}
