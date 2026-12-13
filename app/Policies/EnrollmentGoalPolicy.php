<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;

/**
 * 個人学習目標の認可ポリシー。
 *
 * - 作成 / 編集 / 削除 / 達成マーク / 達成解除: 受講生本人(受講登録の所有者)のみ。コーチ / 管理者 / 他受講生は不可
 * - 閲覧は受講登録詳細画面(EnrollmentPolicy::view: 本人 / 担当コーチ / 管理者)に委ねる。目標単独の閲覧画面は持たない
 *
 * 削除済(SoftDelete)の受講登録に属する目標は、`$goal->enrollment` が解決できないため操作不可。
 * 受講停止状態(修了 / 退会 / 招待中)の受講生は `active-learning` middleware がルート単位で遮断する。
 */
class EnrollmentGoalPolicy
{
    public function create(User $auth, Enrollment $enrollment): bool
    {
        return $auth->role === UserRole::Student
            && ! $enrollment->trashed()
            && $enrollment->user_id === $auth->id;
    }

    public function update(User $auth, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($auth, $goal);
    }

    public function delete(User $auth, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($auth, $goal);
    }

    public function markAchieved(User $auth, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($auth, $goal);
    }

    public function unmarkAchieved(User $auth, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($auth, $goal);
    }

    private function isOwner(User $auth, EnrollmentGoal $goal): bool
    {
        if ($auth->role !== UserRole::Student) {
            return false;
        }

        $enrollment = $goal->enrollment;

        return $enrollment !== null && $enrollment->user_id === $auth->id;
    }
}
