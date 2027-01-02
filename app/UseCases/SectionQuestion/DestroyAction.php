<?php

declare(strict_types=1);

namespace App\UseCases\SectionQuestion;

use App\Exceptions\Content\ContentNotDeletableException;
use App\Models\SectionQuestion;
use Illuminate\Support\Facades\DB;

/**
 * 演習問題の削除ユースケース。受講生の解答がある問題は、学習記録を残すため削除できない。
 */
final class DestroyAction
{
    /**
     * @throws ContentNotDeletableException
     */
    public function __invoke(SectionQuestion $question): void
    {
        DB::transaction(function () use ($question): void {
            if ($question->sectionQuestionAnswers()->exists() || $question->sectionQuestionAttempts()->exists()) {
                throw ContentNotDeletableException::sectionQuestionHasLearningRecords();
            }

            $question->delete();
        });
    }
}
