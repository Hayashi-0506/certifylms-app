<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Exceptions\Announcement\AnnouncementNoRecipientsException;
use App\Models\Announcement;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Services\AnnouncementRecipientService;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * 管理者お知らせを即時配信するユースケース。
 *
 * 1. 配信対象タイプから受講生集合を解決する(AnnouncementRecipientService)
 * 2. 対象が 0 人なら配信履歴を作らず 409(AnnouncementNoRecipientsException)
 * 3. 配信履歴(配信件数 = 対象人数、配信日時 = 現在)を作成し、コミット後に各受講生へ通知(アプリ内 + メール)を送る
 *
 * 送信は同期で行い、受信者ごとの送信失敗は NotificationDispatcher が report して残りの受信者へ送信を続ける。
 * 配信は不可逆のため、作成した履歴を後から更新することはない。
 */
final class StoreAction
{
    public function __construct(
        private readonly AnnouncementRecipientService $recipientService,
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    /**
     * @param array{title: string, body: string, target_type: string, target_certification_id?: string, target_user_id?: string} $validated
     */
    public function __invoke(User $admin, array $validated): Announcement
    {
        $targetType = AnnouncementTargetType::from($validated['target_type']);
        $certificationId = $targetType === AnnouncementTargetType::Certification ? $validated['target_certification_id'] : null;
        $userId = $targetType === AnnouncementTargetType::User ? $validated['target_user_id'] : null;

        $recipients = $this->recipientService->resolve($targetType, $certificationId, $userId);

        if ($recipients->isEmpty()) {
            throw new AnnouncementNoRecipientsException;
        }

        $announcement = DB::transaction(fn () => Announcement::create([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'target_type' => $targetType->value,
            'target_certification_id' => $certificationId,
            'target_user_id' => $userId,
            'dispatched_count' => $recipients->count(),
            'dispatched_at' => now(),
            'created_by_user_id' => $admin->id,
        ]));

        // 配信履歴のコミット後に送る(トランザクションの外)
        $this->dispatcher->send($recipients, new AdminAnnouncementNotification($announcement), actor: $admin);

        return $announcement;
    }
}
