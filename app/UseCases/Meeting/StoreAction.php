<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingReservedNotification;
use App\Services\CoachMeetingLoadService;
use App\Services\GoogleCalendar\GoogleCalendarSyncService;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\Services\NotificationDispatcher;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 受講生の面談予約ユースケース。
 *
 * - 残面談回数を確認し、空いているコーチのうち過去実績が最少の 1 名を自動で割り当て、reserved で確定する
 * - 面談の作成と面談回数の消費は 1 つのトランザクションで行い、どちらかが失敗すれば両方とも取り消す
 * - 同時刻の race condition は (coach_id, scheduled_at) の UNIQUE 違反として検知し、409 へ変換する
 * - Google カレンダーへの予定の登録と担当コーチへの通知は、同じトランザクションの中で `DB::afterCommit()` に登録する。
 *   実行はコミット後なので、ロールバック時には動かず、外部との通信に失敗しても予約は成立したままになる
 */
final class StoreAction
{
    public function __construct(
        private readonly MeetingAvailabilityService $availabilityService,
        private readonly CoachMeetingLoadService $coachLoadService,
        private readonly MeetingQuotaService $quotaService,
        private readonly ConsumeQuotaAction $consumeAction,
        private readonly NotificationDispatcher $notifier,
        private readonly GoogleCalendarSyncService $googleCalendar,
    ) {}

    /**
     * @throws InsufficientMeetingQuotaException
     * @throws MeetingOutOfAvailabilityException
     * @throws MeetingNoAvailableCoachException
     */
    public function __invoke(Enrollment $enrollment, Carbon $scheduledAt, string $topic): Meeting
    {
        $student = $enrollment->user;

        return DB::transaction(function () use ($enrollment, $student, $scheduledAt, $topic) {
            // 同じ受講生の連打・二重送信を直列化する。後から届いた予約は、先の予約の確定後に残数と空き枠を判定する
            // (ロックしないと、面談の INSERT と面談回数の消費がデッドロックし 500 になる)
            User::query()->whereKey($student->id)->lockForUpdate()->first();

            if ($this->quotaService->remaining($student) < 1) {
                throw new InsufficientMeetingQuotaException;
            }

            $this->availabilityService->validateSlot($enrollment->certification, $scheduledAt);

            $candidates = $this->findAvailableCoaches($enrollment->certification, $scheduledAt);
            if ($candidates->isEmpty()) {
                throw new MeetingNoAvailableCoachException;
            }

            $coach = $this->coachLoadService->leastLoadedCoach($candidates);

            try {
                $created = Meeting::create([
                    'enrollment_id' => $enrollment->id,
                    'coach_id' => $coach->id,
                    'student_id' => $student->id,
                    'scheduled_at' => $scheduledAt,
                    'status' => MeetingStatus::Reserved->value,
                    'topic' => $topic,
                    'meeting_url_snapshot' => $coach->meeting_url,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // 同時刻に他受講生が先行予約した race condition: UNIQUE(coach_id, scheduled_at) で弾かれた
                throw new MeetingNoAvailableCoachException($e);
            }

            $transaction = ($this->consumeAction)($student, $created->id);
            $created->update(['meeting_quota_transaction_id' => $transaction->id]);

            $meeting = $created->fresh();

            DB::afterCommit(function () use ($meeting, $student): void {
                // 担当コーチの Google カレンダーへ予定を登録(未連携なら何もしない / 失敗は report のみ)
                $this->googleCalendar->createEventFor($meeting);

                // 自動割当された担当コーチへ予約を通知
                $this->notifier->send($meeting->coach, new MeetingReservedNotification($meeting), actor: $student);
            });

            return $meeting;
        });
    }

    /**
     * 担当コーチ集合のうち、(1) 当該時刻に有効な availability 枠があり、
     * (2) 当該時刻に Meeting を持たず(UNIQUE(coach_id, scheduled_at) は状態を問わないため canceled も含む)、(3) Google カレンダー連携済みなら当該時刻に予定がないコーチ集合を返す。
     *
     * @return Collection<int, User>
     */
    private function findAvailableCoaches(Certification $certification, Carbon $scheduledAt): Collection
    {
        $time = $scheduledAt->format('H:i:s');

        return $certification->coaches()
            ->whereHas('coachAvailabilities', function ($q) use ($scheduledAt, $time) {
                $q->where('day_of_week', $scheduledAt->dayOfWeek)
                    ->where('is_active', true)
                    ->where('start_time', '<=', $time)
                    ->where('end_time', '>', $time);
            })
            ->whereDoesntHave('meetingsAsCoach', function ($q) use ($scheduledAt) {
                $q->where('scheduled_at', $scheduledAt);
            })
            ->with('googleCredential')
            ->get()
            ->reject(fn (User $coach) => $this->availabilityService->isBusyInGoogleCalendar(
                $coach,
                $scheduledAt,
                $scheduledAt->copy()->addHour(),
            ))
            ->values();
    }
}
