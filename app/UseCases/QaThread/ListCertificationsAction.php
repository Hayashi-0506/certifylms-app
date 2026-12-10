<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\UserRole;
use App\Models\Certification;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 質問掲示板で閲覧者が扱える資格の一覧を返すユースケース。一覧の資格チップと投稿フォームの資格セレクトで使う。
 *
 * - admin: 全資格(公開停止中を含む、モデレーション用)
 * - coach: 担当かつ公開中の資格
 * - student: 公開中の資格すべて(受講登録の有無は問わない) = 投稿可能な資格
 */
final class ListCertificationsAction
{
    /**
     * @return Collection<int, Certification>
     */
    public function __invoke(User $viewer): Collection
    {
        $query = Certification::query();

        match ($viewer->role) {
            UserRole::Admin => $query,
            UserRole::Coach => $query->published()->assignedTo($viewer),
            UserRole::Student => $query->published(),
            default => $query->whereRaw('1 = 0'),
        };

        return $query
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'status']);
    }
}
