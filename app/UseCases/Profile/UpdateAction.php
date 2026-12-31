<?php

declare(strict_types=1);

namespace App\UseCases\Profile;

use App\Enums\UserRole;
use App\Models\User;

/**
 * ログイン中ユーザー本人のプロフィール(氏名 / 自己紹介、コーチのみ固定面談 URL)を更新する。
 *
 * メールアドレス / ロール / 状態はこの操作では変更しない(管理者経由のみ)。
 */
final class UpdateAction
{
    /**
     * @param array{name: string, bio?: ?string, meeting_url?: ?string} $validated
     *
     * @return User 更新後のユーザー
     */
    public function __invoke(User $user, array $validated): User
    {
        $attributes = [
            'name' => $validated['name'],
            'bio' => $validated['bio'] ?? null,
        ];

        if ($user->role === UserRole::Coach && array_key_exists('meeting_url', $validated)) {
            $attributes['meeting_url'] = $validated['meeting_url'];
        }

        $user->forceFill($attributes)->save();

        return $user;
    }
}
