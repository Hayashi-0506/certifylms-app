<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PlanStatus;
use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\User;

/**
 * 受講プラン マスタ管理画面の認可ポリシー。全操作を管理者のみに許可する。
 *
 * - delete は「下書き かつ 受講者・プラン履歴から参照されていない」場合のみ true。
 *   詳細画面の削除ボタンは状態を見ずに @can('delete') だけで出し分けているため、削除条件を Policy に持たせて
 *   条件を満たさないプランではボタン自体を出さない。DestroyAction でも同じ条件を再検証する(409)。
 * - 状態遷移(publish / archive / unarchive)の開始状態チェックは各 Action が行う(409)。ボタンの出し分けは Blade が状態で行う。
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
        return $this->isAdmin($auth)
            && $plan->status === PlanStatus::Draft
            && ! $plan->isReferenced();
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
