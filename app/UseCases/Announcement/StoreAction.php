<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Jobs\DispatchAnnouncementJob;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AnnouncementRecipientService;
use Illuminate\Support\Facades\DB;

/**
 * 管理者お知らせを即時配信するユースケース。
 *
 * 1. 配信対象タイプから受講生集合を解決する(AnnouncementRecipientService)
 * 2. 配信履歴(配信件数 = 対象人数、配信日時 = 現在)を作成し、コミット後に各受講生への通知(アプリ内 + メール)をキューに積む
 *
 * 対象が 0 人でもエラーにせず、配信件数 0 の履歴を配信日時つきで残す(誤操作の証跡)。通知は誰にも送らない。
 *
 * リクエストの中で積むのは、受講生 RECIPIENTS_PER_JOB 人ごとに 1 件の DispatchAnnouncementJob だけ。
 * 受講生ごとの送信ジョブへの展開と送信は worker が行うため、対象が多くても画面を待たせない。
 * 配信は不可逆のため、作成した履歴を後から更新することはない。
 */
final class StoreAction
{
    private const RECIPIENTS_PER_JOB = 500;

    public function __construct(
        private readonly AnnouncementRecipientService $recipientService,
    ) {}

    /**
     * @param array{title: string, body: string, target_type: string, target_certification_id?: string|null, target_user_id?: string|null} $validated
     */
    public function __invoke(User $admin, array $validated): Announcement
    {
        $targetType = AnnouncementTargetType::from($validated['target_type']);
        $certificationId = $targetType === AnnouncementTargetType::Certification ? $validated['target_certification_id'] : null;
        $userId = $targetType === AnnouncementTargetType::User ? $validated['target_user_id'] : null;

        $recipients = $this->recipientService->resolve($targetType, $certificationId, $userId);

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

        // 配信履歴のコミット後に積む(トランザクションの外)
        foreach ($recipients->pluck('id')->chunk(self::RECIPIENTS_PER_JOB) as $recipientIds) {
            DispatchAnnouncementJob::dispatch($announcement, $recipientIds->values()->all());
        }

        return $announcement;
    }
}
