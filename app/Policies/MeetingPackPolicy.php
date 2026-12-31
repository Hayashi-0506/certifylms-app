<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\MeetingPack;
use App\Models\User;

/**
 * 面談パック(追加面談購入用 SKU マスタ)の管理画面の認可ポリシー。全操作を管理者のみに許可する。
 *
 * 状態に依存する可否(公開中・購入記録ありは削除不可 / 不正な順序の状態遷移)はドメインルールとして各 Action が判定し、
 * 409(MeetingPackNotDeletableException / MeetingPackInvalidTransitionException)で返す。
 * 詳細画面のボタン出し分けは Blade 側が状態を見て行う(資格マスタの CertificationPolicy と同じ構成)。
 */
class MeetingPackPolicy
{
    public function viewAny(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function view(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function create(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function update(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function delete(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function publish(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function archive(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function unarchive(User $auth, MeetingPack $plan): bool
    {
        return $this->isAdmin($auth);
    }

    private function isAdmin(User $auth): bool
    {
        return $auth->role === UserRole::Admin;
    }
}
