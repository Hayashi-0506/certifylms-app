<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\User;

/**
 * 受講プラン マスタ管理画面の認可ポリシー。全操作を管理者のみに許可する。
 *
 * 状態や受講者の紐づきに依存する可否(削除条件 / 状態遷移の開始状態)はドメインルールとして各 Action が判定し、
 * 409(PlanNotDeletableException / PlanInvalidTransitionException)で返す。
 */
class PlanPolicy
{
    public function viewAny(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function view(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function create(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function update(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function delete(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function publish(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function archive(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function unarchive(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    private function isAdmin(User $auth): bool
    {
        return $auth->role === UserRole::Admin;
    }
}
