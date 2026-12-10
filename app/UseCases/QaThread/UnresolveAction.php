<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Exceptions\QaBoard\QaThreadInvalidTransitionException;
use App\Models\QaThread;
use Illuminate\Support\Facades\DB;

/**
 * 投稿者本人による「未解決に戻す」ユースケース。Resolved → Open に遷移し resolved_at をクリアする。
 * 認可(投稿者本人)は Controller の authorize('unresolve') で判定済の前提。
 */
final class UnresolveAction
{
    /**
     * @throws QaThreadInvalidTransitionException すでに未解決(二重送信など)
     */
    public function __invoke(QaThread $thread): QaThread
    {
        return DB::transaction(function () use ($thread) {
            $locked = QaThread::query()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->status !== QaThreadStatus::Resolved) {
                throw new QaThreadInvalidTransitionException('この質問はすでに未解決です。');
            }

            $locked->update([
                'status' => QaThreadStatus::Open->value,
                'resolved_at' => null,
            ]);

            return $locked;
        });
    }
}
