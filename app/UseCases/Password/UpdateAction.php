<?php

declare(strict_types=1);

namespace App\UseCases\Password;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * ログイン中ユーザー本人のパスワードを変更する(現在のパスワードの確認は FormRequest で実施済み)。
 */
final class UpdateAction
{
    public function __invoke(User $user, string $newPassword): void
    {
        $user->forceFill([
            'password' => Hash::make($newPassword),
        ])->save();
    }
}
