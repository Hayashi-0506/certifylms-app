<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Models\QaThread;
use App\Models\User;

/**
 * 質問掲示板スレッドの認可ポリシー。
 *
 * - view: admin = 全資格(公開停止中を含む) / coach = 担当かつ公開中資格 / student = 公開中資格すべて
 * - create: 受講生のみ(資格の公開判定は QaThread\StoreRequest のバリデーションで行う)
 * - update / resolve / unresolve: 投稿者本人のみ(view 可能であること)。admin の内容編集・解決マーク代行は不可
 * - delete: admin は任意のスレッドをモデレーション削除可。投稿者本人は「回答が 1 件も付いていない」場合のみ削除可
 *   (他者の回答 = 集合知を投稿者の都合で消さないため)
 *
 * 「受講中(in_progress)のみ」の制約は `active-learning` middleware がルート単位で担う。
 */
class QaThreadPolicy
{
    public function viewAny(User $auth): bool
    {
        return in_array($auth->role, [UserRole::Admin, UserRole::Coach, UserRole::Student], true);
    }

    public function view(User $auth, QaThread $thread): bool
    {
        return match ($auth->role) {
            UserRole::Admin => true,
            UserRole::Coach => $this->isPublished($thread)
                && in_array($thread->certification_id, $auth->coachingCertificationIds(), true),
            UserRole::Student => $this->isPublished($thread),
            default => false,
        };
    }

    public function create(User $auth): bool
    {
        return $auth->role === UserRole::Student;
    }

    public function update(User $auth, QaThread $thread): bool
    {
        return $this->isAuthorWithAccess($auth, $thread);
    }

    public function delete(User $auth, QaThread $thread): bool
    {
        if ($auth->role === UserRole::Admin) {
            return true;
        }

        if (! $this->isAuthorWithAccess($auth, $thread)) {
            return false;
        }

        return $thread->replies_count !== null
            ? (int) $thread->replies_count === 0
            : ! $thread->replies()->exists();
    }

    public function resolve(User $auth, QaThread $thread): bool
    {
        return $this->isAuthorWithAccess($auth, $thread);
    }

    public function unresolve(User $auth, QaThread $thread): bool
    {
        return $this->isAuthorWithAccess($auth, $thread);
    }

    private function isAuthorWithAccess(User $auth, QaThread $thread): bool
    {
        return $auth->role === UserRole::Student
            && $thread->isAuthoredBy($auth)
            && $this->view($auth, $thread);
    }

    private function isPublished(QaThread $thread): bool
    {
        $thread->loadMissing('certification');

        return $thread->certification?->status === CertificationStatus::Published;
    }
}
