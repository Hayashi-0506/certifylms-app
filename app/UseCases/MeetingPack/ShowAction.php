<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;

/**
 * 面談パック詳細表示用に、メタ情報(作成者 / 最終更新者)と直近 20 件の購入記録(購入者つき)を読み込むユースケース。
 */
final class ShowAction
{
    public const RECENT_PAYMENTS_LIMIT = 20;

    public function __invoke(MeetingPack $plan): MeetingPack
    {
        return $plan->load([
            'createdBy',
            'updatedBy',
            'payments' => fn ($q) => $q->with('user')
                ->latest()
                ->orderByDesc('id')
                ->limit(self::RECENT_PAYMENTS_LIMIT),
        ]);
    }
}
