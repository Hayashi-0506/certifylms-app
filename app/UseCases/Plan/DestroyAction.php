<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanNotDeletableException;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

/**
 * プランを物理削除するユースケース。下書き かつ 受講者・プラン履歴から参照されていない場合のみ削除できる。
 * 条件は PlanPolicy::delete でも判定するが、参照整合性のドメインルールとして本 Action でも再検証する。
 */
final class DestroyAction
{
    /**
     * @throws PlanNotDeletableException 下書き以外 / 参照あり
     */
    public function __invoke(Plan $plan): void
    {
        if ($plan->status !== PlanStatus::Draft) {
            throw PlanNotDeletableException::notDraft();
        }

        DB::transaction(function () use ($plan) {
            if ($plan->isReferenced()) {
                throw PlanNotDeletableException::referenced();
            }

            $plan->delete();
        });
    }
}
