<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Exceptions\EnrollmentGoal\EnrollmentGoalInvalidTransitionException;
use App\Models\EnrollmentGoal;
use Illuminate\Support\Facades\DB;

/**
 * 個人目標に達成マークを付けるユースケース(未達成 → 達成済、achieved_at に現在日時を記録)。
 */
final class MarkAchievedAction
{
    /**
     * @throws EnrollmentGoalInvalidTransitionException すでに達成済(二重送信など)
     */
    public function __invoke(EnrollmentGoal $goal): EnrollmentGoal
    {
        return DB::transaction(function () use ($goal) {
            $locked = EnrollmentGoal::query()->lockForUpdate()->findOrFail($goal->id);

            if ($locked->isAchieved()) {
                throw EnrollmentGoalInvalidTransitionException::alreadyAchieved();
            }

            $locked->update(['achieved_at' => now()]);

            return $locked;
        });
    }
}
