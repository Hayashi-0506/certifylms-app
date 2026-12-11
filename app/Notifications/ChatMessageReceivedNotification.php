<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\ChatMessage;

/**
 * チャットルームに新しいメッセージが届いたことを、送信者以外のルームメンバーへ知らせる通知。
 */
final class ChatMessageReceivedNotification extends AppNotification
{
    public function __construct(public readonly ChatMessage $chatMessage) {}

    public function type(): NotificationType
    {
        return NotificationType::ChatMessageReceived;
    }

    public function title(): string
    {
        $this->chatMessage->loadMissing('sender');

        return sprintf('%s さんから新着メッセージ', $this->chatMessage->sender?->name ?? '退会ユーザー');
    }

    public function message(): string
    {
        return self::preview($this->chatMessage->body);
    }

    public function path(): string
    {
        return route('chat.show', $this->chatMessage->chat_room_id, false);
    }
}
