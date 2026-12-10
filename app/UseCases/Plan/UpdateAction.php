<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * プランの基本情報を更新するユースケース。`status` は更新せず、状態遷移用 Action(Publish / Archive / Unarchive)に責務分離する。
 *
 * 受講期間・初期付与面談回数を変更しても、受講中ユーザーの plan_expires_at / max_meetings には反映しない
 * (招待時点でユーザー側に複写済の値が正。変更は以降の招待・延長から効く)。
 */
final class UpdateAction
{
    /**
     * @param array{name: string, description?: ?string, duration_days: int|string, default_meeting_quota: int|string, sort_order?: int|string|null} $validated
     */
    public function __invoke(Plan $plan, User $admin, array $validated): Plan
    {
        return DB::transaction(function () use ($plan, $admin, $validated) {
            $plan->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'duration_days' => (int) $validated['duration_days'],
                'default_meeting_quota' => (int) $validated['default_meeting_quota'],
                'sort_order' => (int) ($validated['sort_order'] ?? 0),
                'updated_by_user_id' => $admin->id,
            ]);

            return $plan->fresh();
        });
    }
}
