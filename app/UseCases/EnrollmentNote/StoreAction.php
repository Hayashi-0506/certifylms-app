<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 受講登録配下にコーチメモを追加するユースケース。作成者は操作者(コーチ / 管理者)。
 */
final class StoreAction
{
    /**
     * @param array{body: string} $validated
     */
    public function __invoke(Enrollment $enrollment, User $author, array $validated): EnrollmentNote
    {
        return DB::transaction(fn () => $enrollment->notes()->create([
            'author_id' => $author->id,
            'body' => $validated['body'],
        ]));
    }
}
