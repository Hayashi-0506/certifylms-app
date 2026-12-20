<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use RuntimeException;

/**
 * AI(Gemini)から応答を得られなかったことを表す例外。
 *
 * upstreamStatus は Gemini が返した HTTP ステータス(429 / 500 / 503 等)。
 * タイムアウト・接続失敗・応答が空(安全フィルタでブロック等)のときは null。
 */
class AiChatLlmException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $upstreamStatus = null,
    ) {
        parent::__construct($message);
    }

    /**
     * ai_chat_messages.error_detail に残す文字列(例: "HTTP 503: The model is overloaded.")。
     */
    public function detail(): string
    {
        $prefix = $this->upstreamStatus !== null ? 'HTTP '.$this->upstreamStatus.': ' : '';

        return mb_substr($prefix.$this->getMessage(), 0, 500);
    }
}
