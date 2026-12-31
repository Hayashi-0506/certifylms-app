<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * 公開中でない(下書き / アーカイブ)面談パックを購入しようとしたときの例外(HTTP 422)。
 *
 * 画面からの操作では、Handler が直前の画面へ戻して Flash error で表示する。
 */
final class MeetingPackNotPublishedException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(422, '選択された面談パックは現在購入できません。', $previous);
    }
}
