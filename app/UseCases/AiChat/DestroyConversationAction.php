<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;

/**
 * 会話を削除する Action(受講生本人の手動操作のみ)。メッセージと運用観測メタデータは FK の cascade で消える。
 */
final class DestroyConversationAction
{
    public function __invoke(AiChatConversation $conversation): void
    {
        $conversation->delete();
    }
}
