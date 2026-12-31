<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\User;

/**
 * 面談がキャンセルされたことを、キャンセルした当事者の相手方(受講生 ⇄ コーチ)へ知らせる通知。
 */
final class MeetingCanceledNotification extends AppNotification
{
    public function __construct(
        public readonly Meeting $meeting,
        public readonly User $canceledBy,
    ) {}

    public function type(): NotificationType
    {
        return NotificationType::MeetingCanceled;
    }

    public function title(): string
    {
        return '面談がキャンセルされました';
    }

    public function message(): string
    {
        return sprintf(
            '%s さんが %s の面談をキャンセルしました',
            $this->canceledBy->name ?? '当事者',
            $this->meeting->scheduled_at->format('Y/m/d H:i'),
        );
    }

    /**
     * 遷移先は受信者(キャンセルした人の相手方)の面談一覧。コーチがキャンセルしたら受講生用、受講生ならコーチ用。
     */
    public function path(): string
    {
        $isCanceledByCoach = $this->canceledBy->id === $this->meeting->coach_id;

        return route($isCanceledByCoach ? 'meetings.index' : 'coach.meetings.index', [], false);
    }
}
