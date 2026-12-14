<?php

declare(strict_types=1);

namespace App\UseCases\Avatar;

use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * ログイン中ユーザー本人のアイコン画像を削除し、未設定(イニシャル表示)に戻す。
 *
 * DB を先に null へ更新し、成功後にアップロード済みの実ファイルを削除する。
 * もともと未設定の場合は何もしない(冪等)。
 */
final class DestroyAction
{
    public function __invoke(User $user): User
    {
        $oldPath = $user->storedAvatarPath();

        if ($user->getRawOriginal('avatar_url') === null) {
            return $user;
        }

        $user->forceFill(['avatar_url' => null])->save();

        if ($oldPath !== null) {
            Storage::disk('public')->delete($oldPath);
        }

        return $user;
    }
}
