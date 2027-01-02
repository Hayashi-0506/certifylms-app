<?php

declare(strict_types=1);

namespace App\UseCases\Chapter;

use App\Enums\ContentStatus;
use App\Exceptions\Content\ContentNotDeletableException;
use App\Models\Chapter;
use Illuminate\Support\Facades\DB;

/**
 * Chapter の削除ユースケース。Draft 状態 かつ Section が残っていない場合のみ削除可、Published は削除拒否。
 */
final class DestroyAction
{
    /**
     * @throws ContentNotDeletableException
     */
    public function __invoke(Chapter $chapter): void
    {
        if ($chapter->status !== ContentStatus::Draft) {
            throw ContentNotDeletableException::forChapter();
        }

        DB::transaction(function () use ($chapter): void {
            if ($chapter->sections()->exists()) {
                throw ContentNotDeletableException::chapterHasSections();
            }

            $chapter->delete();
        });
    }
}
