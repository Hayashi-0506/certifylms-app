<?php

declare(strict_types=1);

namespace App\UseCases\Avatar;

use App\Exceptions\Settings\AvatarStorageException;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ログイン中ユーザー本人のアイコン画像をアップロードする(差し替えを含む)。
 *
 * `avatars/{ulid}.{ext}`(拡張子は中身から判定)として public disk に保存し、users.avatar_url に相対パスを記録する。
 * DB 更新に失敗した場合は保存した新ファイルを消して orphan を残さない。
 * 差し替えが成功したら、以前アップロードされていた実ファイルを削除する(外部 URL の場合は何もしない)。
 * 自動リサイズ / 圧縮は行わない(要件でスコープ外)。
 */
final class StoreAction
{
    /**
     * @throws AvatarStorageException
     */
    public function __invoke(User $user, UploadedFile $file): User
    {
        $oldPath = $user->storedAvatarPath();
        // 拡張子はクライアント申告のファイル名ではなく中身から判定した値を使う(evil.php のような名前で公開ディスクに置かれるのを防ぐ)。
        $ext = strtolower($file->guessExtension() ?? 'png');
        $filename = Str::ulid().'.'.$ext;
        $path = User::AVATAR_DIRECTORY.'/'.$filename;

        try {
            $stored = Storage::disk('public')->putFileAs(User::AVATAR_DIRECTORY, $file, $filename);
            if ($stored === false) {
                throw new \RuntimeException('putFileAs returned false.');
            }

            $user->forceFill(['avatar_url' => $path])->save();
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path);
            throw new AvatarStorageException($e);
        }

        if ($oldPath !== null && $oldPath !== $path) {
            Storage::disk('public')->delete($oldPath);
        }

        return $user;
    }
}
