<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingPack;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 公開中、または購入記録がある面談パックを削除しようとした際の例外(HTTP 409)。
 * 受講生の購入画面に並んでいる SKU を消すと購入動線・購入履歴の整合性が崩れるため、アーカイブしてから削除させる。
 * 購入記録(payments)がある SKU は、会計監査のため削除させない(FK も restrictOnDelete)。
 */
final class MeetingPackNotDeletableException extends ConflictHttpException
{
    public static function published(): self
    {
        return new self('公開中の面談パックは削除できません。アーカイブしてから削除してください。');
    }

    public static function hasPayments(): self
    {
        return new self('この面談パックは購入記録があるため削除できません。');
    }

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
