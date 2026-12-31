<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;

/**
 * 受講生の面談回数履歴の閲覧と、追加面談の購入に関する認可。
 */
class MeetingQuotaPolicy
{
    /**
     * 面談回数履歴の閲覧。本人のみ可。
     */
    public function viewHistory(User $auth, User $target): bool
    {
        return $auth->id === $target->id;
    }

    /**
     * 追加面談の購入。学習中の受講生のみ可。
     */
    public function purchase(User $auth): bool
    {
        return $auth->role === UserRole::Student && $auth->status === UserStatus::InProgress;
    }
}
