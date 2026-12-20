<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;

/**
 * 会話タイトルを受講生が手で直す Action。以後、AI による自動タイトル付けはしない(title_edited_at)。
 */
final class UpdateConversationAction
{
    public function __invoke(AiChatConversation $conversation, string $title): AiChatConversation
    {
        $conversation->update([
            'title' => $title,
            'title_edited_at' => now(),
        ]);

        return $conversation;
    }
}
