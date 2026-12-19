<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\Announcement;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * 管理者お知らせ(運営から受講生への一斉配信)を受講生へ届ける通知。
 *
 * 遷移先となる業務画面を持たないため、行クリック後は通知詳細ページ(notifications.show)で本文全文を読む。
 * 通知 ID は送信時に受信者ごとに採番され(database / mail の両チャネルで同じ値)、遷移先パスに埋め込む。
 * 通知詳細ページで全文を表示するため、database チャネルの data に本文全文(body)も保持する。
 */
final class AdminAnnouncementNotification extends AppNotification
{
    public function __construct(public readonly Announcement $announcement) {}

    public function type(): NotificationType
    {
        return NotificationType::AdminAnnouncement;
    }

    public function title(): string
    {
        return $this->announcement->title;
    }

    public function message(): string
    {
        return self::preview($this->announcement->body);
    }

    public function path(): string
    {
        return route('notifications.show', $this->id, false);
    }

    /**
     * @return array{notification_type: string, title: string, message: string, url: string, body: string, announcement_id: string}
     */
    public function toArray(object $notifiable): array
    {
        return array_merge(parent::toArray($notifiable), [
            'body' => $this->announcement->body,
            'announcement_id' => $this->announcement->id,
        ]);
    }

    /**
     * メールには本文全文を載せる(改行ごとに 1 行。空行は詰める)。
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('【Certify LMS】'.$this->title())
            ->greeting(($notifiable->name ?? '').' さん')
            ->line('運営からのお知らせです。');

        foreach (preg_split('/\R/u', $this->announcement->body) ?: [] as $line) {
            if (trim($line) !== '') {
                $mail->line($line);
            }
        }

        return $mail
            ->action('Certify LMS で確認する', url($this->path()))
            ->line('このメールは Certify LMS から自動送信されています。')
            ->salutation('Certify LMS 運営チーム');
    }
}
