<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 受講生 / コーチによる回答投稿ユースケース。投稿でスレッドの updated_at も進む(QaReply::$touches)。
 * 回答受信の通知は本チケットのスコープ外のため発火しない。
 */
final class StoreAction
{
    /**
     * @param array{body: string} $validated QaReply/StoreRequest::rules() で検証済
     */
    public function __invoke(QaThread $thread, User $author, array $validated): QaReply
    {
        return DB::transaction(fn () => $thread->replies()->create([
            'user_id' => $author->id,
            'body' => $validated['body'],
        ]));
    }
}
