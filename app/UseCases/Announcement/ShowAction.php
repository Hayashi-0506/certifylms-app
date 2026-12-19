<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Models\Announcement;

/**
 * 配信済みお知らせ 1 件を、詳細画面の表示に必要な関連とともに返すユースケース。
 */
final class ShowAction
{
    public function __invoke(Announcement $announcement): Announcement
    {
        return $announcement->loadMissing(['targetCertification', 'targetUser', 'createdBy']);
    }
}
