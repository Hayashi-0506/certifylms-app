<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 質問掲示板のスレッド一覧を絞り込み付き・新着順でページネーション取得するユースケース(公開 / 管理者モデレーション共通)。
 *
 * 閲覧範囲は `QaThread::scopeVisibleTo($viewer)` でロール別に絞る(admin = 全件 / coach = 担当かつ公開中 / student = 公開中)。
 * 一覧カードが参照する投稿者・資格は eager load、回答数は withCount で 1 クエリに集約し、件数増加で N+1 にならないようにする。
 */
final class IndexAction
{
    /**
     * @param array{status: string, certification_id: string, keyword: string} $filters QaThread/IndexRequest::filters()
     */
    public function __invoke(User $viewer, array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return QaThread::query()
            ->visibleTo($viewer)
            ->status(QaThreadStatus::fromFilter($filters['status']))
            ->forCertification($filters['certification_id'])
            ->keyword($filters['keyword'])
            ->with(['user', 'certification'])
            ->withCount('replies')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
