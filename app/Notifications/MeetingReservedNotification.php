<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\Meeting;

/**
 * 受講生が面談を予約したことを、自動割当された担当コーチへ知らせる通知。
 */
final class MeetingReservedNotification extends AppNotification
{
    public function __construct(public readonly Meeting $meeting) {}

    public function type(): NotificationType
    {
        return NotificationType::MeetingReserved;
    }

    public function title(): string
    {
        return '面談が予約されました';
    }

    public function message(): string
    {
        $this->meeting->loadMissing('student');

        $message = sprintf(
            '%s さんとの面談: %s',
            $this->meeting->student?->name ?? '受講生',
            $this->meeting->scheduled_at->format('Y/m/d H:i'),
        );

        return $this->meeting->topic ? $message.' / 相談内容: '.self::preview($this->meeting->topic, 60) : $message;
    }

    public function path(): string
    {
        return route('meetings.show', $this->meeting, false);
    }
}
