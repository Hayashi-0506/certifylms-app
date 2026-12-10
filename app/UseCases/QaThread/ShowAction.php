<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaThread;

/**
 * スレッド詳細表示用に、投稿者・資格・回答(投稿順、回答者付き)・回答数をまとめて読み込むユースケース。
 * 回答ごとの回答者は eager load し、回答件数に比例してクエリが増えないようにする。
 */
final class ShowAction
{
    public function __invoke(QaThread $thread): QaThread
    {
        return $thread
            ->load([
                'user',
                'certification',
                'replies' => fn ($q) => $q->orderBy('created_at')->orderBy('id'),
                'replies.user',
            ])
            ->loadCount('replies');
    }
}
