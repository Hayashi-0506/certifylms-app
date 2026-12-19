<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Console\Commands\Mentoring\SendMeetingRemindersCommand;
use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\Models\MeetingReminder;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 面談 1 件に、指定タイミング(前日 / 1 時間前)のリマインダーを送るユースケース。Schedule Command から呼ばれる。
 *
 * 重複配信防止(冪等):
 * 1. 面談行を lockForUpdate で取り直し、「予約済 かつ 時間帯が該当 かつ 未配信」を再確認する
 *    (候補を取得してから処理するまでにキャンセルされた面談には送らない)
 * 2. meeting_reminders に (meeting_id, window) を insertOrIgnore で記録する。UNIQUE 制約により、
 *    コマンドが並行して起動しても記録できるのは 1 プロセスだけで、記録できたプロセスだけが送信する
 * 3. コミット後に当事者(受講生・担当コーチ)へ通知する。配信対象の絞り込み(受講中のみ)と
 *    送信失敗の握りつぶし(report)は NotificationDispatcher が担う
 *
 * 送信より先に「配信済み」を記録するため、送信に失敗しても同じリマインダーは再送しない(二重配信を避けることを優先)。
 *
 * @see SendMeetingRemindersCommand
 */
final class SendMeetingReminderAction
{
    public function __construct(private readonly NotificationDispatcher $notifier) {}

    /**
     * @return bool このプロセスで配信した(配信済みとして記録した)とき true。既に配信済み・対象外なら false
     */
    public function __invoke(Meeting $meeting, MeetingReminderWindow $window): bool
    {
        $now = now();

        $claimed = DB::transaction(function () use ($meeting, $window, $now): ?Meeting {
            $locked = Meeting::query()
                ->whereKey($meeting->id)
                ->dueForReminder($window, $now)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return null;
            }

            $inserted = MeetingReminder::query()->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'meeting_id' => $locked->id,
                'window' => $window->value,
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $inserted === 1 ? $locked : null;
        });

        if ($claimed === null) {
            return false;
        }

        $claimed->load(['student', 'coach']);

        collect([$claimed->student, $claimed->coach])
            ->filter(fn ($user) => $user instanceof User)
            ->each(fn (User $recipient) => $this->notifier->send(
                $recipient,
                new MeetingReminderNotification($claimed, $window, $recipient),
            ));

        return true;
    }
}
