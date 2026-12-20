<?php

declare(strict_types=1);

namespace App\Services\AiChat;

/**
 * LLM の応答 1 回分(本文 + 運用観測メタデータ)。
 */
final class AiChatLlmReply
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $totalTokens = null,
        public readonly ?string $finishReason = null,
    ) {}
}
