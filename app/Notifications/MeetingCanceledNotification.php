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

    public function path(): string
    {
        return route('meetings.show', $this->meeting, false);
    }
}
