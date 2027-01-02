<?php

declare(strict_types=1);

namespace App\Exceptions\Plan;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 削除条件(下書き かつ 受講者もプラン履歴も紐づいていない)を満たさないプランを削除しようとした際の例外(HTTP 409)。
 */
final class PlanNotDeletableException extends ConflictHttpException
{
    public static function notDraft(): self
    {
        return new self('下書き状態のプランのみ削除できます。');
    }

    public static function hasLinkedUsers(): self
    {
        return new self('このプランは受講者が紐づいているため削除できません。');
    }

    public static function hasPlanHistory(): self
    {
        return new self('このプランは過去の利用履歴が残っているため削除できません。');
    }

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
