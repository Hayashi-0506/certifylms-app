<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;

/**
 * SendMessageAction の結果。failure が null なら AI 応答に成功。
 * notConfigured は API キー未設定で AI に送らなかったこと(failure は null、AI 応答は案内文のエラー)。
 */
final class SendMessageResult
{
    public function __construct(
        public readonly AiChatConversation $conversation,
        public readonly AiChatMessage $userMessage,
        public readonly AiChatMessage $assistantMessage,
        public readonly ?AiChatLlmException $failure = null,
        public readonly bool $notConfigured = false,
    ) {}

    public function succeeded(): bool
    {
        return $this->failure === null && ! $this->notConfigured;
    }
}
