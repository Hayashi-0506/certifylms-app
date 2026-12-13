<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Exceptions\EnrollmentGoal\EnrollmentGoalInvalidTransitionException;
use App\Models\EnrollmentGoal;
use Illuminate\Support\Facades\DB;

/**
 * 誤って付けた達成マークを取り消すユースケース(達成済 → 未達成、achieved_at をクリア)。
 */
final class UnmarkAchievedAction
{
    /**
     * @throws EnrollmentGoalInvalidTransitionException まだ未達成(二重送信など)
     */
    public function __invoke(EnrollmentGoal $goal): EnrollmentGoal
    {
        return DB::transaction(function () use ($goal) {
            $locked = EnrollmentGoal::query()->lockForUpdate()->findOrFail($goal->id);

            if (! $locked->isAchieved()) {
                throw EnrollmentGoalInvalidTransitionException::notAchieved();
            }

            $locked->update(['achieved_at' => null]);

            return $locked;
        });
    }
}
