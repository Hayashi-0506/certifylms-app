<?php

declare(strict_types=1);

namespace App\Exceptions\QaBoard;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 質問スレッドの解決状態遷移が不正な場合(解決済を再度解決済にする / 未解決を未解決に戻す)に throw される。
 * 二重送信や別タブでの操作による競合を 409 として扱い、画面には Flash error で伝える。
 */
final class QaThreadInvalidTransitionException extends ConflictHttpException
{
    public function __construct(string $message = 'この質問の状態はすでに変更されています。', ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
