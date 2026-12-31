<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 質問掲示板スレッドの認可ポリシー。
 *
 * - view: admin = 全資格(公開停止中を含む) / coach = 担当かつ公開中資格 / student = 公開中資格すべて
 *   - 公開停止中(公開中以外)の資格のスレッドは、受講生・コーチとも資格自体が見えない扱いとして 404
 *   - コーチの担当外資格のスレッドは 403
 * - create: 受講生のみ(資格の公開判定は QaThread\StoreRequest のバリデーションで行う)
 * - update / resolve / unresolve: 投稿者本人のみ(view 可能であること)。admin の内容編集・解決マーク代行は不可
 * - delete: admin は任意のスレッドをモデレーション削除可、それ以外は投稿者本人のみ。
 *   ここで判定するのは「誰が削除できるか」(権限)だけで、「回答が付いていないか」(状態)は
 *   QaThread\DestroyAction が判定して 409 を返す(投稿者本人でも管理者でも、回答が 1 件でもあれば削除できない)
 *
 * 「受講中(in_progress)のみ」の制約は `active-learning` middleware がルート単位で担う。
 */
class QaThreadPolicy
{
    public function viewAny(User $auth): bool
    {
        return in_array($auth->role, [UserRole::Admin, UserRole::Coach, UserRole::Student], true);
    }

    public function view(User $auth, QaThread $thread): Response
    {
        if ($auth->role === UserRole::Admin) {
            return Response::allow();
        }

        if (! in_array($auth->role, [UserRole::Coach, UserRole::Student], true)) {
            return Response::deny();
        }

        if (! $this->isPublished($thread)) {
            return Response::denyAsNotFound();
        }

        if ($auth->role === UserRole::Coach
            && ! in_array($thread->certification_id, $auth->coachingCertificationIds(), true)) {
            return Response::deny();
        }

        return Response::allow();
    }

    public function create(User $auth): bool
    {
        return $auth->role === UserRole::Student;
    }

    public function update(User $auth, QaThread $thread): Response
    {
        return $this->authorWithAccess($auth, $thread);
    }

    public function delete(User $auth, QaThread $thread): Response
    {
        if ($auth->role === UserRole::Admin) {
            return Response::allow();
        }

        return $this->authorWithAccess($auth, $thread);
    }

    public function resolve(User $auth, QaThread $thread): Response
    {
        return $this->authorWithAccess($auth, $thread);
    }

    public function unresolve(User $auth, QaThread $thread): Response
    {
        return $this->authorWithAccess($auth, $thread);
    }

    /**
     * 閲覧できない場合は view の結果(403 / 404)をそのまま返し、閲覧できる場合は投稿者本人(受講生)かで判定する。
     */
    private function authorWithAccess(User $auth, QaThread $thread): Response
    {
        $view = $this->view($auth, $thread);

        if ($view->denied()) {
            return $view;
        }

        return $auth->role === UserRole::Student && $thread->isAuthoredBy($auth)
            ? Response::allow()
            : Response::deny();
    }

    private function isPublished(QaThread $thread): bool
    {
        $thread->loadMissing('certification');

        return $thread->certification?->status === CertificationStatus::Published;
    }
}
