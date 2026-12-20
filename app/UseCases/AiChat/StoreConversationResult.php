<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;

/**
 * StoreConversationAction の結果。created = false は「同じ教材の既存の会話を再開した」。
 * sent は最初の質問を送ったときの結果(質問なしなら null)。
 */
final class StoreConversationResult
{
    public function __construct(
        public readonly AiChatConversation $conversation,
        public readonly bool $created,
        public readonly ?SendMessageResult $sent = null,
    ) {}
}
