<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Models\Plan;

/**
 * プラン詳細表示用に、契約中(招待中 / 受講中)の受講者一覧(受講期限の近い順)とメタ情報(作成者 / 最終更新者)を読み込むユースケース。
 */
final class ShowAction
{
    public function __invoke(Plan $plan): Plan
    {
        return $plan->load([
            'users' => fn ($q) => $q
                ->whereIn('status', Plan::contractedUserStatuses())
                ->orderBy('plan_expires_at')
                ->orderBy('name'),
            'createdBy',
            'updatedBy',
        ]);
    }
}
