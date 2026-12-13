<?php

declare(strict_types=1);

namespace App\Exceptions\EnrollmentGoal;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 個人目標の達成マーク / 達成解除が不正な状態から呼ばれた際の例外(HTTP 409)。
 * 二重送信や別タブでの操作による競合を、直前画面への Flash エラーで伝える。
 */
final class EnrollmentGoalInvalidTransitionException extends ConflictHttpException
{
    public static function alreadyAchieved(): self
    {
        return new self('この目標はすでに達成済です。');
    }

    public static function notAchieved(): self
    {
        return new self('この目標はまだ達成されていません。');
    }

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
