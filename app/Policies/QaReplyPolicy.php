<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;

/**
 * 質問掲示板の回答の認可ポリシー。スレッドの閲覧可否(QaThreadPolicy::view)を前提に判定する。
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

    public function create(User $auth, QaThread $thread): bool
    {
        return in_array($auth->role, [UserRole::Student, UserRole::Coach], true)
            && $this->threadPolicy->view($auth, $thread);
    }

    public function update(User $auth, QaReply $reply): bool
    {
        return $this->isAuthorWithAccess($auth, $reply);
    }

    public function delete(User $auth, QaReply $reply): bool
    {
        if ($auth->role === UserRole::Admin) {
            return true;
        }

        return $this->isAuthorWithAccess($auth, $reply);
    }

    private function isAuthorWithAccess(User $auth, QaReply $reply): bool
    {
        if (! in_array($auth->role, [UserRole::Student, UserRole::Coach], true)) {
            return false;
        }

        if (! $reply->isAuthoredBy($auth)) {
            return false;
        }

        $reply->loadMissing('thread.certification');

        return $this->threadPolicy->view($auth, $reply->thread);
    }
}
