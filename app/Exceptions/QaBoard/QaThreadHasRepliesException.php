<?php

declare(strict_types=1);

namespace App\Exceptions\QaBoard;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 回答が付いている質問スレッドを削除しようとした際の例外(HTTP 409)。
 * `QaThread\DestroyAction` が投稿者本人・管理者を問わず throw し、画面には Flash error で伝える。
 */
final class QaThreadHasRepliesException extends ConflictHttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('回答が付いているスレッドは削除できません。', $previous);
    }
}
