<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 質問掲示板の回答の認可ポリシー。スレッドの閲覧可否(QaThreadPolicy::view)を前提に判定し、
 * 閲覧できない場合は view の結果(公開停止中資格 = 404 / 担当外資格 = 403)をそのまま返す。
 *
 * - create: 受講生 / コーチのみ(admin は回答不可)。コーチは担当かつ公開中資格のスレッドに限る
 * - update: 回答者本人のみ(admin の内容編集は不可)
 * - delete: admin は任意の回答をモデレーション削除可。それ以外は回答者本人のみ
 */
class QaReplyPolicy
{
    public function __construct(
        private readonly QaThreadPolicy $threadPolicy,
    ) {}

    public function create(User $auth, QaThread $thread): Response
    {
        if (! in_array($auth->role, [UserRole::Student, UserRole::Coach], true)) {
            return Response::deny();
        }

        return $this->threadPolicy->view($auth, $thread);
    }

    public function update(User $auth, QaReply $reply): Response
    {
        return $this->authorWithAccess($auth, $reply);
    }

    public function delete(User $auth, QaReply $reply): Response
    {
        if ($auth->role === UserRole::Admin) {
            return Response::allow();
        }

        return $this->authorWithAccess($auth, $reply);
    }

    private function authorWithAccess(User $auth, QaReply $reply): Response
    {
        if (! in_array($auth->role, [UserRole::Student, UserRole::Coach], true)) {
            return Response::deny();
        }

        $reply->loadMissing('thread.certification');

        $view = $this->threadPolicy->view($auth, $reply->thread);

        if ($view->denied()) {
            return $view;
        }

        return $reply->isAuthoredBy($auth) ? Response::allow() : Response::deny();
    }
}
