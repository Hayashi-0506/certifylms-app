<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 受講生本人の面談一覧(開始時刻の新しい順・20 件ずつ)と、残面談回数を取得するユースケース。
 */
final class IndexAction
{
    public function __construct(
        private readonly MeetingQuotaService $quotaService,
    ) {}

    /**
     * @param string $filter upcoming(今後の予約) / past(キャンセル済・完了済) / all
     *
     * @return array{meetings: LengthAwarePaginator<Meeting>, meetingsRemaining: int}
     */
    public function __invoke(User $student, string $filter): array
    {
        $query = Meeting::query()
            ->with(['enrollment.certification', 'coach'])
            ->forStudent($student)
            ->orderByDesc('scheduled_at');

        $meetings = match ($filter) {
            'past' => $query->past()->paginate(20),
            'all' => $query->paginate(20),
            default => $query->upcoming()->paginate(20),
        };

        return [
            'meetings' => $meetings,
            'meetingsRemaining' => $this->quotaService->remaining($student),
        ];
    }
}
