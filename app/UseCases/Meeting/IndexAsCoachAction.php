<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * コーチ宛の面談一覧を、期間・受講生・受講登録で絞り込み、20 件ずつ取得するユースケース。
 */
final class IndexAsCoachAction
{
    /**
     * @param string $filter upcoming(今後の予約) / past(キャンセル済・完了済) / all
     *
     * @return LengthAwarePaginator<Meeting>
     */
    public function __invoke(User $coach, string $filter, ?string $studentId, ?string $enrollmentId): LengthAwarePaginator
    {
        $query = Meeting::query()
            ->with(['enrollment.certification', 'student'])
            ->forCoach($coach)
            ->when($studentId, fn ($q, $id) => $q->where('student_id', $id))
            ->when($enrollmentId, fn ($q, $id) => $q->where('enrollment_id', $id));

        // upcoming: 次の面談を一番上に置く (昇順) / past + all: 直近の活動を一番上 (降順)
        return match ($filter) {
            'past' => $query->past()->orderByDesc('scheduled_at')->paginate(20),
            'all' => $query->orderByDesc('scheduled_at')->paginate(20),
            default => $query->upcoming()->orderBy('scheduled_at')->paginate(20),
        };
    }
}
