<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\SectionProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 受講解除した資格に、同じ受講生がもう一度受講登録できることを検証する。
 */
class ReEnrollTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    public function test_student_can_enroll_again_and_learning_record_is_restored(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        [, , $section] = $this->makePartChain($certification);
        $examDate = now()->addMonths(2)->toDateString();

        $this->enroll($student, $certification, now()->addMonth()->toDateString());
        $enrollment = Enrollment::query()->sole();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        $this->actingAs($student)->delete(route('enrollments.destroy', $enrollment));
        $this->assertSoftDeleted($enrollment);
        $this->assertNull($student->refresh()->default_enrollment_id);
        $this->assignCoach($coach, $certification); // 解除している間に担当コーチが付いた

        $this->enroll($student, $certification, $examDate)
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $restored = Enrollment::query()->sole();
        $this->assertTrue($restored->is($enrollment));
        $this->assertSame(EnrollmentStatus::Learning, $restored->status);
        $this->assertSame($examDate, $restored->exam_date->toDateString());
        $this->assertSame(1, $restored->sectionProgresses()->count());
        $this->assertSame(['新規登録', '再登録'], $restored->statusLogs()->orderBy('id')->pluck('changed_reason')->all());
        $this->assertSame($restored->id, $student->refresh()->default_enrollment_id);
        $this->assertEqualsCanonicalizing([$student->id, $coach->id], ChatRoom::query()->sole()->members()->pluck('user_id')->all());
    }

    public function test_exam_date_is_cleared_when_enrolling_again_without_it(): void
    {
        $enrollment = Enrollment::factory()->for(Certification::factory()->published())->learning()
            ->for(User::factory()->student()->inProgress())->create(['exam_date' => now()->subDay()]);
        $enrollment->delete();

        $this->enroll($enrollment->user, $enrollment->certification)->assertSessionHas('success');

        $this->assertNull($enrollment->refresh()->exam_date);
        $this->assertNotSoftDeleted($enrollment);
    }

    public function test_active_enrollment_is_still_rejected_as_duplicate(): void
    {
        $enrollment = Enrollment::factory()->for(Certification::factory()->published())->learning()
            ->for(User::factory()->student()->inProgress())->create();

        $this->enroll($enrollment->user, $enrollment->certification)->assertSessionHas('error');

        $this->assertSame(1, Enrollment::withTrashed()->count());
    }

    private function enroll(User $student, Certification $certification, ?string $examDate = null): TestResponse
    {
        return $this->actingAs($student)->post(route('enrollments.store'), [
            'certification_id' => $certification->id,
            'exam_date' => $examDate,
        ]);
    }
}
