<?php

declare(strict_types=1);

namespace App\UseCases\Part;

use App\Enums\ContentStatus;
use App\Exceptions\Content\ContentNotDeletableException;
use App\Models\Part;
use Illuminate\Support\Facades\DB;

/**
 * Part の削除ユースケース。Draft 状態 かつ Chapter が残っていない場合のみ削除可、Published 状態は削除拒否(先に下書きへ戻す必要がある)。
 */
final class DestroyAction
{
    /**
     * @throws ContentNotDeletableException
     */
    public function __invoke(Part $part): void
    {
        if ($part->status !== ContentStatus::Draft) {
            throw ContentNotDeletableException::forPart();
        }

        DB::transaction(function () use ($part): void {
            if ($part->chapters()->exists()) {
                throw ContentNotDeletableException::partHasChapters();
            }

            $part->delete();
        });
    }
}
