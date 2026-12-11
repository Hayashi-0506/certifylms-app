<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\QaReplyReceivedNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * 受講生 / コーチによる回答投稿ユースケース。投稿でスレッドの updated_at も進む(QaReply::$touches)。
 * コミット後、質問者へ回答受信をアプリ内通知 + メールで知らせる(自分の質問への自己回答は通知しない)。
 */
final class StoreAction
{
    public function __construct(
        private readonly NotificationDispatcher $notifier,
    ) {}

    /**
     * @param array{body: string} $validated QaReply/StoreRequest::rules() で検証済
     */
    public function __invoke(QaThread $thread, User $author, array $validated): QaReply
    {
        return DB::transaction(function () use ($thread, $author, $validated) {
            $reply = $thread->replies()->create([
                'user_id' => $author->id,
                'body' => $validated['body'],
            ]);

            DB::afterCommit(function () use ($thread, $reply, $author): void {
                $this->notifier->send(
                    $thread->loadMissing('user')->user,
                    new QaReplyReceivedNotification($reply),
                    actor: $author,
                );
            });

            return $reply;
        });
    }
}
