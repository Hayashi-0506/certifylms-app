<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaThread;
use Illuminate\Support\Facades\DB;

/**
 * 質問スレッドの物理削除ユースケース(投稿者本人 / 管理者モデレーション共通)。
 *
 * 削除可否(投稿者は回答 0 件のときのみ、管理者は常に可)は QaThreadPolicy::delete で判定済の前提。
 * 配下の回答は qa_replies.qa_thread_id の FK(cascadeOnDelete)で連鎖削除される。削除履歴は保持しない。
 */
final class DestroyAction
{
    public function __invoke(QaThread $thread): void
    {
        DB::transaction(fn () => $thread->delete());
    }
}
