<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\User;

/**
 * AI 相談の会話の認可ポリシー(S-A-02)。
 *
 * - viewAny / create: 学習中(受講中)の受講生のみ。コーチ・管理者・招待中 / 卒業 / 退会の受講生は不可
 * - view / update / delete / sendMessage: 上に加えて、会話のオーナー本人のみ(他の受講生・コーチ・管理者は不可)
 */
class AiChatConversationPolicy
{
    public function viewAny(User $auth): bool
    {
        return $this->isLearningStudent($auth);
    }

    public function create(User $auth): bool
    {
        return $this->isLearningStudent($auth);
    }

    public function view(User $auth, AiChatConversation $conversation): bool
    {
        return $this->isOwner($auth, $conversation);
    }

    public function update(User $auth, AiChatConversation $conversation): bool
    {
        return $this->isOwner($auth, $conversation);
    }

    public function delete(User $auth, AiChatConversation $conversation): bool
    {
        return $this->isOwner($auth, $conversation);
    }

    public function sendMessage(User $auth, AiChatConversation $conversation): bool
    {
        return $this->isOwner($auth, $conversation);
    }

    private function isLearningStudent(User $auth): bool
    {
        return $auth->role === UserRole::Student && $auth->status === UserStatus::InProgress;
    }

    private function isOwner(User $auth, AiChatConversation $conversation): bool
    {
        return $this->isLearningStudent($auth) && $conversation->isOwnedBy($auth);
    }
}
