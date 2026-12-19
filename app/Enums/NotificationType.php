<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * アプリ内通知(notifications.data.notification_type)の種別。
 * 値は通知一覧 / 詳細画面(resources/views/notifications)の種別アイコン出し分けと一致させる。
 */
enum NotificationType: string
{
    case ChatMessageReceived = 'chat_message_received';
    case QaReplyReceived = 'qa_reply_received';
    case MeetingReserved = 'meeting_reserved';
    case MeetingCanceled = 'meeting_canceled';
    case MeetingReminder = 'meeting_reminder';
    case AdminAnnouncement = 'admin_announcement';

    public function label(): string
    {
        return match ($this) {
            self::ChatMessageReceived => 'チャット新着',
            self::QaReplyReceived => '質問への回答',
            self::MeetingReserved => '面談予約',
            self::MeetingCanceled => '面談キャンセル',
            self::MeetingReminder => '面談リマインダー',
            self::AdminAnnouncement => '運営からのお知らせ',
        };
    }
}
