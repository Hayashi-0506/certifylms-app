<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\QaReply;

/**
 * 質問掲示板で、自分の質問に回答が付いたことを質問者へ知らせる通知。
 */
final class QaReplyReceivedNotification extends AppNotification
{
    public function __construct(public readonly QaReply $reply) {}

    public function type(): NotificationType
    {
        return NotificationType::QaReplyReceived;
    }

    public function title(): string
    {
        return 'あなたの質問に回答がありました';
    }

    public function message(): string
    {
        $this->reply->loadMissing(['thread', 'user']);

        return sprintf(
            '%s さんが「%s」に回答しました: %s',
            $this->reply->user?->name ?? '退会ユーザー',
            self::preview($this->reply->thread->title, 60),
            self::preview($this->reply->body),
        );
    }

    public function path(): string
    {
        return route('qa-board.show', $this->reply->qa_thread_id, false).'#reply-'.$this->reply->id;
    }
}
