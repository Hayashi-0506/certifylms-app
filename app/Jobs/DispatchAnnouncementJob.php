<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Services\NotificationDispatcher;
use App\Support\RetriesDelivery;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * 管理者お知らせを、受講生ごとの送信ジョブ(アプリ内通知 / メール)に分けてキューへ積むジョブ。
 *
 * 受講生の人数に比例するジョブの登録を worker 側で行い、管理画面のリクエストを待たせない。
 * 登録は 1 つのトランザクションで行うため(beforeCommit = コミットを待たず同じトランザクションで積む)、
 * 途中で失敗しても積みかけのジョブは残らず、再試行しても同じ受講生に二重には届かない。
 *
 * @see StoreAction
 */
final class DispatchAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDelivery, SerializesModels;

    /**
     * @param list<string> $recipientIds
     */
    public function __construct(
        public readonly Announcement $announcement,
        public readonly array $recipientIds,
    ) {}

    public function handle(NotificationDispatcher $dispatcher): void
    {
        $recipients = User::query()->whereKey($this->recipientIds)->orderBy('id')->get();
        $notification = (new AdminAnnouncementNotification($this->announcement))->beforeCommit();

        DB::transaction(fn () => $dispatcher->send($recipients, $notification), 3);
    }
}
