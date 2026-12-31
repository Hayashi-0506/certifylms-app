<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\MeetingReminderWindow;
use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\User;

/**
 * 予約済み面談の事前リマインダー(前日 / 開始 1 時間前)を、面談の当事者(受講生・担当コーチ)へ知らせる通知。
 *
 * 本文に「相手の名前」を入れるため、受信者ごとにインスタンスを作って送る(受講生にはコーチ名、コーチには受講生名)。
 *
 * data には共通項目に加えて meeting_id / window を保存する。SendMeetingReminderAction がこの 2 つで
 * notifications テーブルを検索し、同じ面談・同じタイミングを配信済みか判定する。
 */
final class MeetingReminderNotification extends AppNotification
{
    public function __construct(
        public readonly Meeting $meeting,
        public readonly MeetingReminderWindow $window,
        public readonly User $recipient,
    ) {}

    /**
     * メールを先に送り、成功したときだけアプリ内通知(= 配信済みの記録)を残す。
     * 先にアプリ内通知を残すと、メールの送信に失敗しても配信済みと判定され、次回の起動で再試行されないため。
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function type(): NotificationType
    {
        return NotificationType::MeetingReminder;
    }

    public function title(): string
    {
        return match ($this->window) {
            MeetingReminderWindow::Eve => '明日、面談の予定があります',
            MeetingReminderWindow::OneHourBefore => 'まもなく面談が始まります(1 時間前)',
        };
    }

    public function message(): string
    {
        $this->meeting->loadMissing(['student', 'coach']);

        $message = sprintf(
            '%s との面談: %s〜%s',
            $this->counterpartLabel(),
            $this->meeting->scheduled_at->format('Y/m/d H:i'),
            $this->meeting->scheduled_at->copy()->addMinutes(60)->format('H:i'),
        );

        return $this->meeting->topic ? $message.' / 相談内容: '.self::preview($this->meeting->topic, 60) : $message;
    }

    public function path(): string
    {
        return route('meetings.show', $this->meeting, false);
    }

    /**
     * @return array{notification_type: string, title: string, message: string, url: string, meeting_id: string, window: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...parent::toArray($notifiable),
            'meeting_id' => $this->meeting->id,
            'window' => $this->window->value,
        ];
    }

    /**
     * リマインダーのメールは、面談 URL をすぐ確認できるよう面談詳細へ直接リンクする。
     */
    protected function mailPath(): string
    {
        return $this->path();
    }

    /**
     * 受信者から見た面談相手の表示名。受講生にはコーチ名、コーチには受講生名を返す。
     */
    private function counterpartLabel(): string
    {
        if ($this->recipient->id === $this->meeting->coach_id) {
            return ($this->meeting->student?->name ?? '受講生').' さん';
        }

        return ($this->meeting->coach?->name ?? '担当').' コーチ';
    }
}
