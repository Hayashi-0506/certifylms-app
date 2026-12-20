<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AI 相談メッセージの発言者。
 *
 * - User: 受講生の質問
 * - Assistant: AI(Gemini)の応答
 */
enum AiChatMessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';

    /**
     * Gemini API の contents[].role に渡す値。
     */
    public function geminiRole(): string
    {
        return match ($this) {
            self::User => 'user',
            self::Assistant => 'model',
        };
    }
}
