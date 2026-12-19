<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Models\Announcement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 配信履歴を配信日時の新しい順にページネーション取得するユースケース。
 * 一覧に表示する対象資格 / 対象ユーザー / 配信者は eager load して N+1 を避ける。
 */
final class IndexAction
{
    public function __invoke(int $perPage = 20): LengthAwarePaginator
    {
        return Announcement::query()
            ->with(['targetCertification', 'targetUser', 'createdBy'])
            ->latestDispatched()
            ->paginate($perPage)
            ->withQueryString();
    }
}
