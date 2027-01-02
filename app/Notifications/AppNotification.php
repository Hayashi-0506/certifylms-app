<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\NotificationDispatcher;
use App\Support\RetriesDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * 業務イベント通知の基底クラス。アプリ内通知(database チャネル)とメール(mail チャネル)の 2 経路で同じ内容を届ける。
 *
 * database チャネルの data は通知一覧画面が参照する形に揃える:
 * - notification_type: NotificationType の値(種別アイコンの出し分けに使う)
 * - title / message: 一覧の 1 行に表示する見出しと本文
 * - url: 行クリック(既読化)後の遷移先。環境に依存しないようルート相対パス(/qa-board/... 等)で保持する
 *
 * メールのリンク先は通知一覧画面(mailPath)。
 *
 * 配信はキュー経由。受信者 × チャネルごとに 1 ジョブになり、失敗したチャネルだけが再試行される(RetriesDelivery)。
 * 送信は NotificationDispatcher 経由で行い、配信対象の絞り込みはそちらが担う。
 */
abstract class AppNotification extends Notification implements ShouldQueue
{
    use Queueable, RetriesDelivery;

    abstract public function type(): NotificationType;

    abstract public function title(): string;

    abstract public function message(): string;

    /**
     * 遷移先のルート相対パス(例: /qa-board/01J...)。
     */
    abstract public function path(): string;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * worker が送る直前に呼ばれる。キューで待っている間に退会・卒業した人には送らない。
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! $notifiable instanceof User || app(NotificationDispatcher::class)->isEligible($notifiable);
    }

    /**
     * @return array{notification_type: string, title: string, message: string, url: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'notification_type' => $this->type()->value,
            'title' => $this->title(),
            'message' => $this->message(),
            'url' => $this->path(),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('【Certify LMS】'.$this->title())
            ->greeting(($notifiable->name ?? '').' さん')
            ->line($this->message())
            ->action('Certify LMS で確認する', url($this->mailPath()))
            ->line('このメールは Certify LMS から自動送信されています。')
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * メールのリンク先のルート相対パス。既定は通知一覧画面。
     */
    protected function mailPath(): string
    {
        return route('notifications.index', [], false);
    }

    /**
     * 本文プレビュー用に改行を詰めて指定文字数で切り詰める。
     */
    protected static function preview(string $text, int $width = 80): string
    {
        return mb_strimwidth((string) preg_replace('/\s+/u', ' ', trim($text)), 0, $width, '…');
    }
}
