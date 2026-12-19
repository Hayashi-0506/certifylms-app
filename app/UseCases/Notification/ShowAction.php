<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知詳細ページ(運営お知らせなど、遷移先の業務画面を持たない通知の全文表示)用に通知 1 件を返すユースケース。
 *
 * メールのリンクから直接開いた場合も読んだことになるよう、未読なら既読化する
 * (既読済の通知は read_at を更新せず、初回に既読化した日時を保持する)。
 */
final class ShowAction
{
    public function __invoke(DatabaseNotification $notification): DatabaseNotification
    {
        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return $notification;
    }
}
