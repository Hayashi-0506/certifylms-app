<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知 1 件を既読化し、行クリック後の遷移先を返すユースケース。
 *
 * - 既読済の通知は read_at を更新しない(初回に既読化した日時を保持)
 * - 遷移先は通知 data.url(ルート相対パス)。外部 URL へのオープンリダイレクトを防ぐため、
 *   `/` で始まり `//` で始まらないパスのみ採用し、それ以外・未設定は通知一覧へ戻す
 */
final class MarkAsReadAction
{
    public function __invoke(DatabaseNotification $notification): string
    {
        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return self::destinationOf($notification);
    }

    /**
     * 行クリック後の遷移先。通知一覧画面(フォーム POST)と通知 JSON API(ポップオーバー)で同じ判定を使う。
     */
    public static function destinationOf(DatabaseNotification $notification): string
    {
        $url = is_array($notification->data) ? ($notification->data['url'] ?? null) : null;

        if (is_string($url) && str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        return route('notifications.index');
    }
}
