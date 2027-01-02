<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Learning;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\User;
use App\Services\Learning\ProgressSummary;
use App\Services\LearningProgressService;
use App\UseCases\Dashboard\ViewModels\StudentDashboardViewModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 学習進捗を表示する 4 画面が、LearningProgressService の集計結果をそのまま表示することの HTTP 統合テスト。
 * 教材は 1 Part・2 Chapter・3 Section で、受講生は Chapter 1 の Section を 2 件中 2 件、Chapter 2 を未読とする。
 */
class ProgressDisplayTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    private User $student;

    private Enrollment $enrollment;

    private Part $part;

    /** @var array<int, Chapter> */
    private array $chapters;

    protected function setUp(): void
    {
        parent::setUp();

        $certification = Certification::factory()->published()->create();
        $this->student = User::factory()->student()->inProgress()->create();
        $this->enrollment = Enrollment::factory()->for($this->student)->for($certification)->learning()->create();
        $this->part = Part::factory()->forCertification($certification)->published()->create();
        $this->chapters = [
            Chapter::factory()->forPart($this->part)->published()->create(['order' => 1]),
            Chapter::factory()->forPart($this->part)->published()->create(['order' => 2]),
        ];
        Section::factory()->forChapter($this->chapters[0])->published()->count(2)->create()
            ->each(fn (Section $section) => SectionProgress::factory()
                ->forEnrollment($this->enrollment)
                ->forSection($section)
                ->create());
        Section::factory()->forChapter($this->chapters[1])->published()->create();
    }

    public function test_enrollment_detail_shows_progress_to_staff(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach, $this->enrollment->certification);

        foreach ([$coach, User::factory()->admin()->inProgress()->create()] as $staff) {
            $this->actingAs($staff)
                ->get(route('enrollments.show', $this->enrollment))
                ->assertOk()
                ->assertSeeInOrder(['67%', '2 / 3', '1 / 2', '0 / 1']);
        }
    }

    public function test_enrollment_detail_does_not_aggregate_progress_for_student(): void
    {
        $service = Mockery::mock(LearningProgressService::class);
        $service->shouldNotReceive('summarize');
        $this->app->instance(LearningProgressService::class, $service);

        $this->actingAs($this->student)
            ->get(route('enrollments.show', $this->enrollment))
            ->assertOk()
            ->assertViewHas('progress', null);
    }

    public function test_learning_top_shows_progress(): void
    {
        $this->actingAs($this->student)
            ->get(route('learning.enrollments.show', $this->enrollment))
            ->assertOk()
            ->assertViewHas('progress', fn (ProgressSummary $progress): bool => $progress->partsTotal === 1)
            ->assertSeeInOrder(['2 / 3', '67% 達成']);
    }

    public function test_part_detail_shows_completed_sections_by_chapter(): void
    {
        $this->actingAs($this->student)
            ->get(route('learning.parts.show', $this->part))
            ->assertOk()
            ->assertViewHas('completedByChapter', [$this->chapters[0]->id => 2])
            ->assertSee('0 / 1 読了');
    }

    public function test_student_dashboard_shows_progress_on_enrollment_card(): void
    {
        $this->actingAs($this->student)
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertViewHas('viewModel', fn (StudentDashboardViewModel $viewModel): bool => $viewModel->enrollmentCards->first()->progressRatio === 0.6667)
            ->assertSee('67%');
    }

    public function test_student_dashboard_is_still_shown_when_progress_aggregation_fails(): void
    {
        $service = Mockery::mock(LearningProgressService::class);
        $service->shouldReceive('batchSectionCompletionRatios')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(LearningProgressService::class, $service);

        $this->actingAs($this->student)
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertViewHas('viewModel', fn (StudentDashboardViewModel $viewModel): bool => $viewModel->enrollmentCards->first()->progressRatio === null);
    }
}
