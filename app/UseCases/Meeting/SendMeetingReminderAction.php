<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Console\Commands\Mentoring\SendMeetingRemindersCommand;
use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use App\Services\NotificationDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 面談 1 件に、指定タイミング(前日 / 1 時間前)のリマインダーを送るユースケース。Schedule Command から呼ばれる。
 *
 * 当事者(受講生・担当コーチ)ごとに次の順で処理する。どちらかが未設定・削除済みなら、その分は飛ばして続ける。
 * 1. 面談行を lockForUpdate で取り直し、「予約済 かつ 時間帯が該当」を再確認する
 *    (候補を取得してから処理するまでにキャンセルされた面談には送らない)
 * 2. notifications テーブルを data->meeting_id と data->window で検索し、配信済みなら送らない
 * 3. メールのジョブをキューに積み、アプリ内通知(= 配信済みの記録)を書き込む。配信対象の絞り込み(受講中のみ)は
 *    NotificationDispatcher が担う
 *
 * メールの送信は worker が行い、失敗したらキューが再試行する。次回の起動は配信済みと判定するため、二重には積まない。
 *
 * 業務イベントの通知と違い、3 もトランザクションの中で行う(beforeCommit)。メールのジョブと配信済みの記録が同時に確定し、
 * 片方だけ残ることがない。面談行のロックを「配信済みの確認 → 記録」の間保持することで、コマンドが並行して
 * 起動しても(手動実行など withoutOverlapping が効かない場合も)二重に送らない。
 *
 * @see SendMeetingRemindersCommand
 */
final class SendMeetingReminderAction
{
    public function __construct(private readonly NotificationDispatcher $notifier) {}

    /**
     * @param CarbonInterface $now 時間帯の判定に使う時刻(コマンドの起動時刻)
     *
     * @return bool 当事者の 1 人以上に配信(キューへの登録)できたとき true。配信済み・対象外・全員の登録に失敗したときは false
     */
    public function __invoke(Meeting $meeting, MeetingReminderWindow $window, CarbonInterface $now): bool
    {
        $sent = 0;

        foreach ([$meeting->student, $meeting->coach] as $recipient) {
            if ($recipient instanceof User) {
                $sent += $this->sendTo($recipient, $meeting, $window, $now);
            }
        }

        return $sent > 0;
    }

    private function sendTo(User $recipient, Meeting $meeting, MeetingReminderWindow $window, CarbonInterface $now): int
    {
        return DB::transaction(function () use ($recipient, $meeting, $window, $now): int {
            $locked = Meeting::query()
                ->whereKey($meeting->id)
                ->dueForReminder($window, $now)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $this->alreadySent($recipient, $locked, $window)) {
                return 0;
            }

            return $this->notifier->send(
                $recipient,
                (new MeetingReminderNotification($locked, $window, $recipient))->beforeCommit(),
            );
        }, 3);
    }

    private function alreadySent(User $recipient, Meeting $meeting, MeetingReminderWindow $window): bool
    {
        return $recipient->notifications()
            ->where('type', MeetingReminderNotification::class)
            ->where('data->meeting_id', $meeting->id)
            ->where('data->window', $window->value)
            ->exists();
    }
}
