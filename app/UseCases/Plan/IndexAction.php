<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * プラン一覧をプラン名キーワード・状態で絞り込み、並び順(sort_order 昇順 → 新しい順)でページネーション取得するユースケース。
 * 各行の「受講者数」は契約中(招待中 / 受講中)のユーザー数を withCount で 1 クエリに集約する。
 */
final class IndexAction
{
    public function __invoke(?string $keyword, ?PlanStatus $status, int $perPage = 20): LengthAwarePaginator
    {
        return Plan::query()
            ->keyword($keyword)
            ->when($status !== null, fn ($q) => $q->where('status', $status->value))
            ->withCount(['users' => fn ($q) => $q->whereIn('status', Plan::contractedUserStatuses())])
            ->ordered()
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
