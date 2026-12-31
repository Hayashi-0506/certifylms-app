<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;

/**
 * SendMessageAction の結果。failure が null なら AI 応答に成功。
 */
final class SendMessageResult
{
    public function __construct(
        public readonly AiChatConversation $conversation,
        public readonly AiChatMessage $userMessage,
        public readonly AiChatMessage $assistantMessage,
        public readonly ?AiChatLlmException $failure = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->failure === null;
    }
}
