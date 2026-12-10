<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingPack;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 公開中の面談パックを削除しようとした際の例外(HTTP 409)。
 * 受講生の購入画面に並んでいる SKU を消すと購入動線・購入履歴の整合性が崩れるため、アーカイブしてから削除させる。
 */
final class MeetingPackNotDeletableException extends ConflictHttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('公開中の面談パックは削除できません。アーカイブしてから削除してください。', $previous);
    }
}
