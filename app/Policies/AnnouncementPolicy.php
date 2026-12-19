<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\User;

/**
 * 管理者お知らせ(配信履歴)の認可ポリシー。配信履歴の閲覧と新規配信を管理者のみに許可する。
 *
 * 配信は不可逆のため update / delete(編集 / 取消 / 再配信)の ability は定義しない(= 常に拒否)。
 */
class AnnouncementPolicy
{
    public function viewAny(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function view(User $auth, Announcement $announcement): bool
    {
        return $this->isAdmin($auth);
    }

    public function create(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    private function isAdmin(User $auth): bool
    {
        return $auth->role === UserRole::Admin;
    }
}
