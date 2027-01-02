<?php

declare(strict_types=1);

namespace App\UseCases\Section;

use App\Enums\ContentStatus;
use App\Exceptions\Content\ContentNotDeletableException;
use App\Models\Section;
use Illuminate\Support\Facades\DB;

/**
 * Section の削除ユースケース。Draft 状態 かつ 画像・受講生の学習記録がない場合のみ削除可、Published は削除拒否。
 */
final class DestroyAction
{
    /**
     * @throws ContentNotDeletableException
     */
    public function __invoke(Section $section): void
    {
        if ($section->status !== ContentStatus::Draft) {
            throw ContentNotDeletableException::forSection();
        }

        DB::transaction(function () use ($section): void {
            if ($section->images()->exists()) {
                throw ContentNotDeletableException::sectionHasImages();
            }

            if ($this->hasLearningRecords($section)) {
                throw ContentNotDeletableException::sectionHasLearningRecords();
            }

            $section->delete();
        });
    }

    /**
     * 受講生の記録(学習時間 / 読了 / 配下の演習問題への解答)が 1 件でもあるか。
     */
    private function hasLearningRecords(Section $section): bool
    {
        return $section->learningSessions()->exists()
            || $section->progresses()->exists()
            || $section->questions()->whereHas('sectionQuestionAnswers')->exists()
            || $section->questions()->whereHas('sectionQuestionAttempts')->exists();
    }
}
