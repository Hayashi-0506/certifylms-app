<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Exceptions\QaBoard\QaThreadInvalidTransitionException;
use App\Models\QaThread;
use Illuminate\Support\Facades\DB;

/**
 * 投稿者本人による「解決済にする」ユースケース。Open → Resolved に遷移し resolved_at を記録する。
 * 認可(投稿者本人)は Controller の authorize('resolve') で判定済の前提。
 */
final class ResolveAction
{
    /**
     * @throws QaThreadInvalidTransitionException すでに解決済(二重送信など)
     */
    public function __invoke(QaThread $thread): QaThread
    {
        return DB::transaction(function () use ($thread) {
            $locked = QaThread::query()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->status !== QaThreadStatus::Open) {
                throw new QaThreadInvalidTransitionException('この質問はすでに解決済です。');
            }

            $locked->update([
                'status' => QaThreadStatus::Resolved->value,
                'resolved_at' => now(),
            ]);

            return $locked;
        });
    }
}
