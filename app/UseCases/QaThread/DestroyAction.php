<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Exceptions\QaBoard\QaThreadHasRepliesException;
use App\Models\QaThread;
use Illuminate\Support\Facades\DB;

/**
 * 質問スレッドの物理削除ユースケース(投稿者本人 / 管理者モデレーション共通)。
 *
 * 「誰が削除できるか」(投稿者本人 / 管理者)は QaThreadPolicy::delete で判定済の前提。
 * ここでは「削除できる状態か」を判定し、回答が 1 件でも付いていれば投稿者本人・管理者を問わず 409 にする。
 * 管理者が回答付きスレッドを消す場合は、先に回答を削除してからスレッドを削除する(2 段階)。
 * qa_replies.qa_thread_id は restrictOnDelete のため、判定と削除の間に回答が付いても DB が削除を拒否する。
 * 削除履歴は保持しない。
 */
final class DestroyAction
{
    /**
     * @throws QaThreadHasRepliesException 回答が 1 件以上付いている
     */
    public function __invoke(QaThread $thread): void
    {
        DB::transaction(function () use ($thread): void {
            if ($thread->replies()->exists()) {
                throw new QaThreadHasRepliesException;
            }

            $thread->delete();
        });
    }
}
