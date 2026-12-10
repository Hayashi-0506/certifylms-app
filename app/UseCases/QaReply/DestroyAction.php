<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Models\QaReply;
use Illuminate\Support\Facades\DB;

/**
 * 回答の物理削除ユースケース(回答者本人 / 管理者モデレーション共通)。削除履歴は保持しない。
 * 認可は QaReplyPolicy::delete で判定済の前提。
 */
final class DestroyAction
{
    public function __invoke(QaReply $reply): void
    {
        DB::transaction(fn () => $reply->delete());
    }
}
