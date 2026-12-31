<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 個人目標の追加 / 編集 / 削除(受講生本人のみ)と入力検証を検証する。
 */
class CrudTest extends TestCase
{
    use RefreshDatabase;

    private function ownEnrollment(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();

        return [$student, $enrollment];
    }

    public function test_student_can_add_goal_to_own_enrollment(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();

        $this->actingAs($student)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => '過去問 5 年分を解き終える',
                'description' => '午前・午後とも',
                'target_date' => '2030-01-31',
                'achieved_at' => now()->toDateTimeString(),
            ])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', '目標を追加しました。');

        $goal = EnrollmentGoal::query()->sole();
        $this->assertSame($enrollment->id, $goal->enrollment_id);
        $this->assertSame('過去問 5 年分を解き終える', $goal->title);
        $this->assertSame('2030-01-31', $goal->target_date->toDateString());
        $this->assertNull($goal->achieved_at, '追加時は未達成になる(achieved_at を送っても無視)');
    }

    public function test_optional_fields_can_be_omitted(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '学習計画を立てる', 'description' => '', 'target_date' => ''])
            ->assertSessionHasNoErrors();

        $goal = EnrollmentGoal::query()->sole();
        $this->assertNull($goal->description);
        $this->assertNull($goal->target_date);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function invalidValues(): array
    {
        return [
            'title 未入力' => ['title', ''],
            'title 101 文字' => ['title', str_repeat('あ', 101)],
            'description 1001 文字' => ['description', str_repeat('あ', 1001)],
            'target_date 日付でない文字列' => ['target_date', 'abc'],
            'target_date 存在しない日付' => ['target_date', '2030-02-30'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_invalid_input(string $field, mixed $value): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $input = array_merge(['title' => '目標', 'description' => null, 'target_date' => null], [$field => $value]);

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), $input)
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('enrollment_goals', 0);
    }

    public function test_accepts_boundary_values(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => str_repeat('あ', 100),
                'description' => str_repeat('あ', 1000),
                'target_date' => today()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_invalid_target_date_message(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '目標', 'target_date' => 'abc'])
            ->assertSessionHasErrors(['target_date' => '目標期日 は有効な日付ではありません。']);
    }

    public function test_past_target_date_can_be_stored(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $yesterday = today()->subDay()->toDateString();

        // 受講生が過去の目標を後から記録できる
        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '過去の目標', 'target_date' => $yesterday])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '目標を追加しました。');

        $this->assertSame($yesterday, EnrollmentGoal::query()->sole()->target_date->toDateString());
    }

    public function test_target_date_can_be_changed_to_past(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['target_date' => today()->addDays(10)->toDateString()]);
        $past = today()->subDays(5)->toDateString();

        $this->actingAs($student)
            ->patch(route('enrollment-goals.update', $goal), ['title' => $goal->title, 'target_date' => $past])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '目標を更新しました。');

        $this->assertSame($past, $goal->refresh()->target_date->toDateString());
    }

    public function test_cannot_add_goal_to_others_enrollment(): void
    {
        [, $enrollment] = $this->ownEnrollment();
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '他人の目標'])
            ->assertForbidden();

        $this->assertDatabaseCount('enrollment_goals', 0);
    }

    public function test_owner_can_edit_and_update_goal(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->create(['title' => '元の目標']);

        $this->actingAs($student)
            ->get(route('enrollment-goals.edit', $goal))
            ->assertOk()
            ->assertSee('元の目標');

        $this->actingAs($student)
            ->patch(route('enrollment-goals.update', $goal), [
                'title' => '更新後の目標',
                'description' => '詳細を追記',
                'target_date' => '2030-03-31',
            ])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', '目標を更新しました。');

        $goal->refresh();
        $this->assertSame('更新後の目標', $goal->title);
        $this->assertSame('詳細を追記', $goal->description);
        $this->assertSame('2030-03-31', $goal->target_date->toDateString());
        $this->assertNotNull($goal->achieved_at, '編集では達成状態を変えない');
    }

    public function test_update_validates_input(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '元の目標']);

        $this->actingAs($student)
            ->patch(route('enrollment-goals.update', $goal), ['title' => '', 'target_date' => 'abc'])
            ->assertSessionHasErrors(['title', 'target_date']);

        $this->assertSame('元の目標', $goal->refresh()->title);
    }

    public function test_owner_can_delete_goal(): void
    {
        [$student, $enrollment] = $this->ownEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($student)
            ->delete(route('enrollment-goals.destroy', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success', '目標を削除しました。');

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_other_student_cannot_edit_update_or_delete(): void
    {
        [, $enrollment] = $this->ownEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '元の目標']);
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)->get(route('enrollment-goals.edit', $goal))->assertForbidden();
        $this->actingAs($other)->patch(route('enrollment-goals.update', $goal), ['title' => '改ざん'])->assertForbidden();
        $this->actingAs($other)->delete(route('enrollment-goals.destroy', $goal))->assertForbidden();

        $this->assertSame('元の目標', $goal->refresh()->title);
    }

    public function test_unknown_goal_is_not_found(): void
    {
        [$student] = $this->ownEnrollment();

        $this->actingAs($student)
            ->get(route('enrollment-goals.edit', ['goal' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']))
            ->assertNotFound();
    }
}
