<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/**
 * アプリ内通知(DatabaseNotification)の認可ポリシー。本人宛の通知のみ閲覧・既読化できる。
 */
class NotificationPolicy
{
    public function view(User $auth, DatabaseNotification $notification): bool
    {
        return $this->isOwnedBy($auth, $notification);
    }

    public function update(User $auth, DatabaseNotification $notification): bool
    {
        return $this->isOwnedBy($auth, $notification);
    }

    private function isOwnedBy(User $auth, DatabaseNotification $notification): bool
    {
        return $notification->notifiable_type === $auth->getMorphClass()
            && (string) $notification->notifiable_id === (string) $auth->getKey();
    }
}
