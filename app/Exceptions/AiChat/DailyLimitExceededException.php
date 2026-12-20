<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 受講生がその日の AI 相談の送信回数の上限に達したことを表す例外(429)。
 */
class DailyLimitExceededException extends HttpException
{
    public const MESSAGE = '本日の AI 相談の利用上限に達しました。明日 0:00 以降に再度ご利用ください。';

    public function __construct()
    {
        parent::__construct(429, self::MESSAGE);
    }
}
