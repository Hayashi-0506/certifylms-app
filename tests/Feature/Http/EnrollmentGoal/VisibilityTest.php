<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 受講登録詳細画面(enrollments.show)に組み込まれた個人目標一覧の閲覧範囲と表示を検証する。
 *
 * - 本人: 一覧 + 追加フォーム + 各操作ボタン
 * - 担当コーチ / 管理者: 一覧の閲覧のみ(フォーム・操作ボタンなし)、操作エンドポイントは 403
 * - 他受講生: 受講登録詳細自体が 403
 */
class VisibilityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: User, 2: Enrollment}
     */
    private function setUpEnrollmentWithCoach(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $certification->id, 'user_id' => $coach->id]);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();

        return [$student, $coach, $enrollment];
    }

    public function test_owner_sees_goals_in_display_order_with_form_and_actions(): void
    {
        [$student, , $enrollment] = $this->setUpEnrollmentWithCoach();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->create(['title' => '達成済の目標']);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->withoutTargetDate()->create(['title' => '期日なしの目標']);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '期日が遠い目標', 'target_date' => now()->addDays(30)->toDateString()]);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '期日が近い目標', 'target_date' => now()->addDays(3)->toDateString()]);

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('個人目標')
            ->assertSee('目標を追加')
            ->assertSeeInOrder(['期日が近い目標', '期日が遠い目標', '期日なしの目標', '達成済の目標'])
            ->assertSee(route('enrollment-goals.edit', $enrollment->goals->first()), false)
            ->assertSee('この目標を削除しますか');
    }

    public function test_owner_sees_empty_message(): void
    {
        [$student, , $enrollment] = $this->setUpEnrollmentWithCoach();

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertSee('まだ目標が登録されていません。');
    }

    public function test_assigned_coach_and_admin_can_only_view(): void
    {
        [, $coach, $enrollment] = $this->setUpEnrollmentWithCoach();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '受講生の目標']);
        $admin = User::factory()->admin()->inProgress()->create();

        foreach ([$coach, $admin] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('enrollments.show', $enrollment))
                ->assertOk()
                ->assertSee('受講生の目標')
                ->assertDontSee('目標を追加')
                ->assertDontSee(route('enrollment-goals.edit', $goal), false)
                ->assertDontSee('この目標を削除しますか');

            $this->actingAs($viewer)->post(route('enrollments.goals.store', $enrollment), ['title' => 'x'])->assertForbidden();
            $this->actingAs($viewer)->patch(route('enrollment-goals.update', $goal), ['title' => 'x'])->assertForbidden();
            $this->actingAs($viewer)->post(route('enrollment-goals.markAchieved', $goal))->assertForbidden();
            $this->actingAs($viewer)->delete(route('enrollment-goals.destroy', $goal))->assertForbidden();
        }

        $this->assertSame('受講生の目標', $goal->refresh()->title);
        $this->assertNull($goal->achieved_at);
    }

    public function test_coach_sees_empty_message_for_student_without_goals(): void
    {
        [, $coach, $enrollment] = $this->setUpEnrollmentWithCoach();

        $this->actingAs($coach)
            ->get(route('enrollments.show', $enrollment))
            ->assertSee('この受講生はまだ目標を登録していません。');
    }

    public function test_other_student_cannot_reach_others_enrollment(): void
    {
        [, , $enrollment] = $this->setUpEnrollmentWithCoach();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->get(route('enrollments.show', $enrollment))
            ->assertForbidden();
    }

    public function test_unassigned_coach_cannot_reach_enrollment(): void
    {
        [, , $enrollment] = $this->setUpEnrollmentWithCoach();

        $this->actingAs(User::factory()->coach()->inProgress()->create())
            ->get(route('enrollments.show', $enrollment))
            ->assertForbidden();
    }

    public function test_suspended_student_cannot_operate_goals(): void
    {
        $graduated = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()->for($graduated)->passed()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($graduated)->post(route('enrollments.goals.store', $enrollment), ['title' => 'x'])->assertForbidden();
        $this->actingAs($graduated)->post(route('enrollment-goals.markAchieved', $goal))->assertForbidden();

        $this->assertDatabaseCount('enrollment_goals', 1);
    }
}
