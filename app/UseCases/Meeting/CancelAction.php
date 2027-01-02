<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingCanceledNotification;
use App\Services\GoogleCalendar\GoogleCalendarSyncService;
use App\Services\NotificationDispatcher;
use App\UseCases\MeetingQuota\RefundQuotaAction;
use Illuminate\Support\Facades\DB;

/**
 * 当事者(受講生 or コーチ)による面談キャンセルユースケース。
 *
 * - reserved かつ開始前のみキャンセルできる。消費済の面談回数 1 回分を、操作者ではなく予約した受講生へ返却する
 * - 状態の更新と返却は 1 つのトランザクションで行い、どちらかが失敗すれば両方とも取り消す
 * - Google カレンダーの予定の削除と相手方への通知は、同じトランザクションの中で `DB::afterCommit()` に登録する。
 *   実行はコミット後なので、ロールバック時には動かず、外部との通信に失敗してもキャンセルは成立したままになる
 */
final class CancelAction
{
    public function __construct(
        private readonly RefundQuotaAction $refundAction,
        private readonly NotificationDispatcher $notifier,
        private readonly GoogleCalendarSyncService $googleCalendar,
    ) {}

    /**
     * @param User $actor キャンセルする当事者(認可は MeetingPolicy::cancel で済ませておく)
     *
     * @throws MeetingStatusTransitionException
     * @throws MeetingAlreadyStartedException
     */
    public function __invoke(Meeting $meeting, User $actor): Meeting
    {
        return DB::transaction(function () use ($meeting, $actor) {
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== MeetingStatus::Reserved) {
                throw MeetingStatusTransitionException::forCancel();
            }

            if ($locked->scheduled_at->lessThanOrEqualTo(now())) {
                throw new MeetingAlreadyStartedException;
            }

            $locked->update([
                'status' => MeetingStatus::Canceled->value,
                'canceled_by_user_id' => $actor->id,
                'canceled_at' => now(),
            ]);

            // 返却先は操作者ではなく予約した受講生。退会済み(SoftDelete)でもキャンセルできるよう withTrashed で取得する
            ($this->refundAction)($locked->student()->withTrashed()->firstOrFail(), $locked->id);

            DB::afterCommit(function () use ($meeting, $actor): void {
                $meeting->refresh()->loadMissing(['student', 'coach']);

                // 登録済みの Google カレンダーの予定を削除(未登録・連携解除済みなら何もしない / 失敗は report のみ)
                $this->googleCalendar->deleteEventFor($meeting);

                // キャンセルした当事者の相手方(受講生 ⇄ コーチ)へ通知
                $this->notifier->send(
                    [$meeting->student, $meeting->coach],
                    new MeetingCanceledNotification($meeting, $actor),
                    actor: $actor,
                );
            });

            return $meeting;
        });
    }
}
