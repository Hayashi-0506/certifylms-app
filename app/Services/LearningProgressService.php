<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ContentStatus;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Services\Learning\ProgressSummary;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 受講生の学習進捗(Section / Chapter / Part / 資格 の完了数・完了率)の集計を提供する Service。
 *
 * 集計の前提は全メソッド共通:
 * - 対象は公開済の教材のみ。Section は親の Chapter / Part も公開済のものに限る
 * - Section は読了マーク(section_progresses)があれば完了
 * - Chapter / Part は、配下の対象 Section が 1 件以上あり、そのすべてが読了済なら完了
 * - 完了率は 0.0〜1.0(小数第 4 位で四捨五入)。対象が 0 件なら 0.0
 *
 * 受講生ダッシュボードの Action テストで Mockery 経由 mock するため `final` は付けない。
 */
class LearningProgressService
{
    /**
     * 1 件の受講登録について、Section / Chapter / Part / 資格 の 4 階層の進捗サマリを算出する。
     */
    public function summarize(Enrollment $enrollment): ProgressSummary
    {
        $sectionTotals = $this->fetchSectionTotals($enrollment);
        $partsTotal = $this->countPublishedParts($enrollment);
        $chaptersTotal = $this->countPublishedChapters($enrollment);
        $chaptersCompleted = $this->countCompletedChapters($enrollment);
        $partsCompleted = $this->countCompletedParts($enrollment);

        $sectionsTotal = (int) $sectionTotals->sections_total;
        $sectionsCompleted = (int) $sectionTotals->sections_completed;
        $sectionRatio = $this->ratio($sectionsCompleted, $sectionsTotal);

        return new ProgressSummary(
            sectionsTotal: $sectionsTotal,
            sectionsCompleted: $sectionsCompleted,
            sectionCompletionRatio: $sectionRatio,
            chaptersTotal: $chaptersTotal,
            chaptersCompleted: $chaptersCompleted,
            chapterCompletionRatio: $this->ratio($chaptersCompleted, $chaptersTotal),
            partsTotal: $partsTotal,
            partsCompleted: $partsCompleted,
            partCompletionRatio: $this->ratio($partsCompleted, $partsTotal),
            overallCompletionRatio: $sectionRatio,
        );
    }

    /**
     * 複数の受講登録の Section 単位の完了率を 1 クエリでまとめて算出する(N+1 回避)。
     * 値は `summarize()` の overallCompletionRatio と一致する。
     *
     * @param Collection<int, Enrollment> $enrollments
     *
     * @return array<string, float> キーは Enrollment.id。渡した受講登録はすべて含む
     */
    public function batchSectionCompletionRatios(Collection $enrollments): array
    {
        if ($enrollments->isEmpty()) {
            return [];
        }

        $enrollmentIds = $enrollments->pluck('id')->all();
        $certificationIds = $enrollments->pluck('certification_id')->unique()->values()->all();

        $rows = DB::table('sections')
            ->join('chapters', 'chapters.id', '=', 'sections.chapter_id')
            ->join('parts', 'parts.id', '=', 'chapters.part_id')
            ->join('enrollments', 'enrollments.certification_id', '=', 'parts.certification_id')
            ->leftJoin('section_progresses', function (JoinClause $join): void {
                $join->on('section_progresses.section_id', '=', 'sections.id')
                    ->on('section_progresses.enrollment_id', '=', 'enrollments.id');
            })
            ->whereIn('enrollments.id', $enrollmentIds)
            ->whereIn('parts.certification_id', $certificationIds)
            ->where('parts.status', ContentStatus::Published->value)
            ->where('chapters.status', ContentStatus::Published->value)
            ->where('sections.status', ContentStatus::Published->value)
            ->groupBy('enrollments.id')
            ->selectRaw('enrollments.id AS enrollment_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done')
            ->get();

        // 対象の Section が無い受講登録は集計行が返らないため、先に 0.0 で埋めておく
        $ratios = array_fill_keys($enrollmentIds, 0.0);
        foreach ($rows as $row) {
            $ratios[(string) $row->enrollment_id] = $this->ratio((int) $row->done, (int) $row->total);
        }

        return $ratios;
    }

    /**
     * 渡した Chapter ごとの読了済 Section 数(公開済のみ)を 1 クエリでまとめて数える。
     * Chapter / Part 自体の公開状態は見ないため、呼び出し側で公開済に絞った Chapter を渡すこと。
     *
     * @param Collection<int, Chapter> $chapters
     *
     * @return array<string, int> キーは Chapter.id。読了済 Section が無い Chapter は含まない
     */
    public function countCompletedSectionsByChapter(Enrollment $enrollment, Collection $chapters): array
    {
        if ($chapters->isEmpty()) {
            return [];
        }

        return DB::table('sections')
            ->join('section_progresses', $this->progressOf($enrollment))
            ->whereIn('sections.chapter_id', $chapters->pluck('id'))
            ->where('sections.status', ContentStatus::Published->value)
            ->groupBy('sections.chapter_id')
            ->selectRaw('sections.chapter_id AS chapter_id, COUNT(*) AS done')
            ->get()
            ->mapWithKeys(fn (\stdClass $row): array => [(string) $row->chapter_id => (int) $row->done])
            ->all();
    }

    private function countPublishedParts(Enrollment $enrollment): int
    {
        return Part::query()
            ->where('certification_id', $enrollment->certification_id)
            ->where('status', ContentStatus::Published->value)
            ->count();
    }

    private function countPublishedChapters(Enrollment $enrollment): int
    {
        return Chapter::query()
            ->whereHas('part', function ($q) use ($enrollment) {
                $q->where('certification_id', $enrollment->certification_id)
                    ->where('status', ContentStatus::Published->value);
            })
            ->where('status', ContentStatus::Published->value)
            ->count();
    }

    /**
     * @return \stdClass sections_total(対象 Section 数)/ sections_completed(うち読了済の数)
     */
    private function fetchSectionTotals(Enrollment $enrollment): \stdClass
    {
        return DB::table('sections')
            ->join('chapters', 'chapters.id', '=', 'sections.chapter_id')
            ->join('parts', 'parts.id', '=', 'chapters.part_id')
            ->leftJoin('section_progresses', $this->progressOf($enrollment))
            ->where('parts.certification_id', $enrollment->certification_id)
            ->where('parts.status', ContentStatus::Published->value)
            ->where('chapters.status', ContentStatus::Published->value)
            ->where('sections.status', ContentStatus::Published->value)
            ->selectRaw('COUNT(sections.id) AS sections_total, COUNT(section_progresses.id) AS sections_completed')
            ->first();
    }

    private function countCompletedChapters(Enrollment $enrollment): int
    {
        $query = DB::table('chapters')
            ->join('parts', 'parts.id', '=', 'chapters.part_id')
            ->leftJoin('sections', function (JoinClause $join): void {
                $join->on('sections.chapter_id', '=', 'chapters.id')
                    ->where('sections.status', ContentStatus::Published->value);
            })
            ->leftJoin('section_progresses', $this->progressOf($enrollment))
            ->where('parts.certification_id', $enrollment->certification_id)
            ->where('parts.status', ContentStatus::Published->value)
            ->where('chapters.status', ContentStatus::Published->value)
            ->groupBy('chapters.id')
            ->selectRaw('chapters.id AS chapter_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done');

        return $this->countFullyCompleted($query);
    }

    private function countCompletedParts(Enrollment $enrollment): int
    {
        $query = DB::table('parts')
            ->leftJoin('chapters', function (JoinClause $join): void {
                $join->on('chapters.part_id', '=', 'parts.id')
                    ->where('chapters.status', ContentStatus::Published->value);
            })
            ->leftJoin('sections', function (JoinClause $join): void {
                $join->on('sections.chapter_id', '=', 'chapters.id')
                    ->where('sections.status', ContentStatus::Published->value);
            })
            ->leftJoin('section_progresses', $this->progressOf($enrollment))
            ->where('parts.certification_id', $enrollment->certification_id)
            ->where('parts.status', ContentStatus::Published->value)
            ->groupBy('parts.id')
            ->selectRaw('parts.id AS part_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done');

        return $this->countFullyCompleted($query);
    }

    /**
     * sections に対し、指定した受講登録の読了マークだけを結合する条件。
     */
    private function progressOf(Enrollment $enrollment): \Closure
    {
        return function (JoinClause $join) use ($enrollment): void {
            $join->on('section_progresses.section_id', '=', 'sections.id')
                ->where('section_progresses.enrollment_id', '=', $enrollment->id);
        };
    }

    /**
     * 集計行(total / done)のうち、対象 Section が 1 件以上あり全件読了済の行を数える。
     */
    private function countFullyCompleted(Builder $query): int
    {
        return $query->get()
            ->filter(fn (\stdClass $row): bool => (int) $row->total > 0 && (int) $row->total === (int) $row->done)
            ->count();
    }

    private function ratio(int $completed, int $total): float
    {
        return $total === 0 ? 0.0 : round($completed / $total, 4);
    }
}
