<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 面談パック一覧をパック名キーワード・状態で絞り込み、ページネーション取得するユースケース。
 * 公開中を先頭にまとめ、公開中どうし・それ以外どうしは並び順(sort_order 昇順 → 新しい順)で並べる。
 * 一覧の「購入数」列のため、購入記録の件数(payments_count)も数える。
 */
final class IndexAction
{
    public function __invoke(?string $keyword, ?MeetingPackStatus $status, int $perPage = 20): LengthAwarePaginator
    {
        return MeetingPack::query()
            ->withCount('payments')
            ->keyword($keyword)
            ->when($status !== null, fn ($q) => $q->where('status', $status->value))
            ->publishedFirst()
            ->ordered()
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
