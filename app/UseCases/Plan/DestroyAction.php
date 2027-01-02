<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanNotDeletableException;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

/**
 * プランを物理削除するユースケース。下書き かつ 受講者もプラン履歴も紐づいていない場合のみ削除できる。
 * 条件を満たさない場合は PlanNotDeletableException(409)。PlanPolicy::delete は管理者かどうかだけを判定する。
 */
final class DestroyAction
{
    /**
     * @throws PlanNotDeletableException 下書き以外 / 受講者の紐づきあり / プラン履歴あり
     */
    public function __invoke(Plan $plan): void
    {
        if ($plan->status !== PlanStatus::Draft) {
            throw PlanNotDeletableException::notDraft();
        }

        DB::transaction(function () use ($plan) {
            if ($plan->hasLinkedUsers()) {
                throw PlanNotDeletableException::hasLinkedUsers();
            }

            // 別のプランへ移った受講者の履歴。外部キーが restrictOnDelete のため、残っていると削除できない
            if ($plan->userPlanLogs()->exists()) {
                throw PlanNotDeletableException::hasPlanHistory();
            }

            $plan->delete();
        });
    }
}
