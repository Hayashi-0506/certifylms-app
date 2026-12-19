<?php

declare(strict_types=1);

namespace App\Exceptions\Announcement;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * お知らせの配信対象に該当する受講生が 1 人もいない場合の例外(HTTP 409)。
 * 配信実績 0 件の履歴を残さないよう、お知らせを作成せずに直前画面へ戻す。
 */
final class AnnouncementNoRecipientsException extends ConflictHttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('配信対象に該当する受講中の受講生がいないため、配信できませんでした。', $previous);
    }
}
