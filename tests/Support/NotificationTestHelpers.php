<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

/**
 * 通知一覧・既読化テスト用に、notifications テーブルへ通知を直接作るヘルパー。
 */
trait NotificationTestHelpers
{
    /**
     * @param array<string, mixed> $data
     */
    private function makeNotification(User $user, array $data = [], bool $read = false, ?\DateTimeInterface $createdAt = null): DatabaseNotification
    {
        $createdAt ??= now();

        /** @var DatabaseNotification */
        return $user->notifications()->create([
            'id' => strtolower((string) Str::ulid()),
            'type' => 'App\\Notifications\\QaReplyReceivedNotification',
            'data' => array_merge([
                'notification_type' => 'qa_reply_received',
                'title' => 'あなたの質問に回答がありました',
                'message' => 'テスト通知',
                'url' => '/qa-board',
            ], $data),
            'read_at' => $read ? now() : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
