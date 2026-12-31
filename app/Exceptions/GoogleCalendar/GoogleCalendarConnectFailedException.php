<?php

declare(strict_types=1);

namespace App\Exceptions\GoogleCalendar;

use RuntimeException;
use Throwable;

/**
 * state の検証は通ったが、連携を完了できなかったことを表す例外(同意画面でのキャンセル / 認可コード不正 / Google 障害 等)。
 *
 * Controller が $redirectPath へ戻し、メッセージを Flash error で表示する。
 */
final class GoogleCalendarConnectFailedException extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly string $redirectPath,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function cancelled(string $redirectPath): self
    {
        return new self('Google カレンダーとの連携をキャンセルしました。', $redirectPath);
    }

    public static function exchangeFailed(string $redirectPath, Throwable $previous): self
    {
        return new self(
            'Google カレンダーと連携できませんでした。同意画面でカレンダーへのアクセスをすべて許可して、もう一度お試しください。',
            $redirectPath,
            $previous,
        );
    }
}
