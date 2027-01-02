<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Services\LearningProgressService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LearningProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_summarize_counts_each_level_and_rounds_ratio_to_four_decimals(): void
    {
        // Arrange: Part A(Chapter 1 は全読了 / Chapter 2 は一部読了)、Part B(全読了)、Part C(未読)
        $enrollment = $this->makeEnrollment();
        $partA = $this->makePart($enrollment);
        $this->makeChapter($partA, $enrollment, read: 2);
        $this->makeChapter($partA, $enrollment, read: 1, unread: 1);
        $this->makeChapter($this->makePart($enrollment), $enrollment, read: 1);
        $this->makeChapter($this->makePart($enrollment), $enrollment, unread: 1);

        // Act
        $summary = app(LearningProgressService::class)->summarize($enrollment);

        // Assert
        $this->assertSame([4, 6], [$summary->sectionsCompleted, $summary->sectionsTotal]);
        $this->assertSame([2, 4], [$summary->chaptersCompleted, $summary->chaptersTotal]);
        $this->assertSame([1, 3], [$summary->partsCompleted, $summary->partsTotal]);
        $this->assertSame(0.6667, $summary->sectionCompletionRatio);
        $this->assertSame(0.5, $summary->chapterCompletionRatio);
        $this->assertSame(0.3333, $summary->partCompletionRatio);
        $this->assertSame(0.6667, $summary->overallCompletionRatio, '資格全体の完了率は Section 単位の完了率のはず');
    }

    public function test_summarize_returns_zero_when_certification_has_no_content(): void
    {
        $summary = app(LearningProgressService::class)->summarize($this->makeEnrollment());

        $this->assertSame([0, 0, 0], [$summary->sectionsTotal, $summary->chaptersTotal, $summary->partsTotal]);
        $this->assertSame([0, 0, 0], [$summary->sectionsCompleted, $summary->chaptersCompleted, $summary->partsCompleted]);
        $this->assertSame(0.0, $summary->sectionCompletionRatio);
        $this->assertSame(0.0, $summary->chapterCompletionRatio);
        $this->assertSame(0.0, $summary->partCompletionRatio);
        $this->assertSame(0.0, $summary->overallCompletionRatio);
    }

    public function test_draft_contents_are_ignored_even_if_they_were_read(): void
    {
        // Arrange: 公開済は読了 1 件のみ。下書きの Section / Chapter / Part には、全読了のものと未読を含むものがある
        $enrollment = $this->makeEnrollment();
        $part = $this->makePart($enrollment);
        $chapter = $this->makeChapter($part, $enrollment, read: 1);
        $this->makeSection($chapter, published: false);
        $this->markRead($enrollment, $this->makeSection($chapter, published: false));
        $this->makeChapter($part, $enrollment, read: 1, published: false);
        $this->makeChapter($part, $enrollment, unread: 1, published: false);
        $this->makeChapter($this->makePart($enrollment, published: false), $enrollment, read: 1);
        $this->makeChapter($this->makePart($enrollment, published: false), $enrollment, unread: 1);
        $service = app(LearningProgressService::class);

        // Act
        $summary = $service->summarize($enrollment);
        $ratios = $service->batchSectionCompletionRatios(new EloquentCollection([$enrollment]));

        // Assert
        $this->assertSame([1, 1], [$summary->sectionsCompleted, $summary->sectionsTotal]);
        $this->assertSame([1, 1], [$summary->chaptersCompleted, $summary->chaptersTotal]);
        $this->assertSame([1, 1], [$summary->partsCompleted, $summary->partsTotal]);
        $this->assertSame([$enrollment->id => 1.0], $ratios);
    }

    public function test_summarize_does_not_treat_contents_without_sections_as_completed(): void
    {
        // Arrange: Part A は全読了の Chapter と Section の無い Chapter、Part B は Chapter なし
        $enrollment = $this->makeEnrollment();
        $partA = $this->makePart($enrollment);
        $this->makeChapter($partA, $enrollment, read: 1);
        $this->makeChapter($partA, $enrollment);
        $this->makePart($enrollment);

        // Act
        $summary = app(LearningProgressService::class)->summarize($enrollment);

        // Assert: Section の無い Chapter は完了に数えないが、親 Part の完了も妨げない
        $this->assertSame([1, 2], [$summary->chaptersCompleted, $summary->chaptersTotal]);
        $this->assertSame([1, 2], [$summary->partsCompleted, $summary->partsTotal]);
    }

    public function test_summarize_ignores_other_enrollments_and_other_certifications(): void
    {
        // Arrange: 同じ資格を全読了した別の受講生と、全読了済みの別の資格
        $enrollment = $this->makeEnrollment();
        $other = Enrollment::factory()->for($enrollment->certification)->learning()->create();
        $this->makeChapter($this->makePart($enrollment), $other, read: 2);
        $otherCertification = $this->makeEnrollment();
        $this->makeChapter($this->makePart($otherCertification), $enrollment, read: 1);

        // Act
        $summary = app(LearningProgressService::class)->summarize($enrollment);

        // Assert
        $this->assertSame([0, 2], [$summary->sectionsCompleted, $summary->sectionsTotal]);
        $this->assertSame([0, 1], [$summary->chaptersCompleted, $summary->chaptersTotal]);
        $this->assertSame([0, 1], [$summary->partsCompleted, $summary->partsTotal]);
    }

    public function test_batch_ratios_match_summarize_for_every_enrollment(): void
    {
        // Arrange: 同じ資格の 2 名(1/3 読了・未読)、別の資格の 1 名(全読了、下書きあり)、教材の無い資格の 1 名
        $partial = $this->makeEnrollment();
        $unread = Enrollment::factory()->for($partial->certification)->learning()->create();
        $this->makeChapter($this->makePart($partial), $partial, read: 1, unread: 2);
        $completed = $this->makeEnrollment();
        $part = $this->makePart($completed);
        $this->makeChapter($part, $completed, read: 2);
        $this->makeChapter($part, $completed, unread: 1, published: false);
        $withoutContent = $this->makeEnrollment();
        $enrollments = new EloquentCollection([$partial, $unread, $completed, $withoutContent]);
        $service = app(LearningProgressService::class);

        // Act
        $ratios = $service->batchSectionCompletionRatios($enrollments);

        // Assert
        $this->assertSame([
            $partial->id => 0.3333,
            $unread->id => 0.0,
            $completed->id => 1.0,
            $withoutContent->id => 0.0,
        ], $ratios);
        foreach ($enrollments as $enrollment) {
            $this->assertSame($service->summarize($enrollment)->overallCompletionRatio, $ratios[$enrollment->id]);
        }
    }

    public function test_batch_ratios_use_one_query_and_none_when_empty(): void
    {
        $enrollments = new EloquentCollection([$this->makeEnrollment(), $this->makeEnrollment(), $this->makeEnrollment()]);
        $service = app(LearningProgressService::class);
        DB::enableQueryLog();

        $this->assertSame([], $service->batchSectionCompletionRatios(new EloquentCollection));
        $this->assertCount(0, DB::getQueryLog(), '受講登録が無ければクエリを発行しないはず');

        $service->batchSectionCompletionRatios($enrollments);
        $this->assertCount(1, DB::getQueryLog(), '件数によらず 1 クエリのはず');
    }

    public function test_count_completed_sections_by_chapter_returns_only_chapters_with_read_sections(): void
    {
        // Arrange: 読了 2 件(ほかに未読と、読了済の下書き)、未読のみ、対象に渡さない Chapter
        $enrollment = $this->makeEnrollment();
        $part = $this->makePart($enrollment);
        $chapter = $this->makeChapter($part, $enrollment, read: 2, unread: 1);
        $this->markRead($enrollment, $this->makeSection($chapter, published: false));
        $unreadChapter = $this->makeChapter($part, $enrollment, unread: 1);
        $this->makeChapter($part, $enrollment, read: 1);
        $other = Enrollment::factory()->for($enrollment->certification)->learning()->create();
        $this->markRead($other, $unreadChapter->sections()->firstOrFail());

        // Act
        $counts = app(LearningProgressService::class)
            ->countCompletedSectionsByChapter($enrollment, new EloquentCollection([$chapter, $unreadChapter]));

        // Assert
        $this->assertSame([$chapter->id => 2], $counts);
    }

    public function test_count_completed_sections_by_chapter_returns_empty_without_query_when_no_chapters(): void
    {
        $enrollment = $this->makeEnrollment();
        DB::enableQueryLog();

        $counts = app(LearningProgressService::class)
            ->countCompletedSectionsByChapter($enrollment, new EloquentCollection);

        $this->assertSame([], $counts);
        $this->assertCount(0, DB::getQueryLog());
    }

    private function makeEnrollment(): Enrollment
    {
        return Enrollment::factory()
            ->for(Certification::factory()->published()->create())
            ->learning()
            ->create();
    }

    private function makePart(Enrollment $enrollment, bool $published = true): Part
    {
        $factory = Part::factory()->forCertification($enrollment->certification);

        return ($published ? $factory->published() : $factory->draft())->create();
    }

    /**
     * 公開済 Section を読了 `$read` 件・未読 `$unread` 件だけ持つ Chapter を作る。
     */
    private function makeChapter(
        Part $part,
        Enrollment $reader,
        int $read = 0,
        int $unread = 0,
        bool $published = true,
    ): Chapter {
        $factory = Chapter::factory()->forPart($part);
        $chapter = ($published ? $factory->published() : $factory->draft())->create();

        for ($i = 0; $i < $read; $i++) {
            $this->markRead($reader, $this->makeSection($chapter));
        }
        for ($i = 0; $i < $unread; $i++) {
            $this->makeSection($chapter);
        }

        return $chapter;
    }

    private function makeSection(Chapter $chapter, bool $published = true): Section
    {
        $factory = Section::factory()->forChapter($chapter);

        return ($published ? $factory->published() : $factory->draft())->create();
    }

    private function markRead(Enrollment $enrollment, Section $section): void
    {
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
    }
}
