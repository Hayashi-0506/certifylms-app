<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 本人宛の通知を新しい順にページネーション取得するユースケース。tab = unread のときは未読のみ。
 */
final class IndexAction
{
    public function __invoke(User $user, string $tab, int $perPage = 20): LengthAwarePaginator
    {
        $query = $tab === 'unread' ? $user->unreadNotifications() : $user->notifications();

        return $query
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
