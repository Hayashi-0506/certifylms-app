<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 面談リマインダーの配信タイミング(notifications:send-meeting-reminders の --window に渡す値)。
 *
 * - Eve: 前日。面談日の前日に、翌日(暦日)に予定されている予約済み面談を通知する
 * - OneHourBefore: 開始 1 時間前。これから 60 分以内に始まる予約済み面談を通知する
 *
 * 1 面談 × 1 タイミングにつき 1 回だけ配信する(meeting_reminders の UNIQUE で担保)。
 */
enum MeetingReminderWindow: string
{
    case Eve = 'eve';
    case OneHourBefore = 'one_hour_before';

    public function label(): string
    {
        return match ($this) {
            self::Eve => '前日',
            self::OneHourBefore => '1 時間前',
        };
    }
}
