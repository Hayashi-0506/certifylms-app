<?php

declare(strict_types=1);

namespace App\Console\Commands\Mentoring;

use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\UseCases\Meeting\SendMeetingReminderAction;
use Illuminate\Console\Command;

/**
 * 予約済み面談の事前リマインダー(前日 / 開始 1 時間前)を当事者へ配信する Schedule Command。
 *
 * - `--window=eve`: 翌日に予定されている面談へ前日リマインダーを送る(毎日 1 回起動)
 * - `--window=one_hour_before`: 55〜65 分後に始まる面談へ直前リマインダーを送る(5 分間隔で起動)
 *
 * 二重配信の防止は SendMeetingReminderAction が担うため、重複起動・手動での再実行をしても同じ通知は 1 回しか届かない。
 * メールの送信は worker が行い、失敗したらキューのリトライで再送される(RetriesDelivery)。
 * 処理中にキャンセルされた面談が候補から外れても取りこぼさないよう、主キー基準(chunkById)で分割取得する。
 * 時間帯の判定がぶれないよう、起動時刻を 1 回だけ取得して全件に使う。
 */
class SendMeetingRemindersCommand extends Command
{
    protected $signature = 'notifications:send-meeting-reminders
        {--window= : 配信タイミング(eve = 前日 / one_hour_before = 1 時間前)}';

    protected $description = '予約済み面談のリマインダー通知(前日 / 1 時間前)を受講生・担当コーチへ配信する';

    public function handle(SendMeetingReminderAction $action): int
    {
        $window = MeetingReminderWindow::tryFrom((string) $this->option('window'));
        if ($window === null) {
            $this->error(sprintf(
                '--window には %s のいずれかを指定してください。',
                implode(' / ', array_column(MeetingReminderWindow::cases(), 'value')),
            ));

            return self::INVALID;
        }

        $now = now();
        $count = 0;

        Meeting::query()
            ->dueForReminder($window, $now)
            ->with(['student', 'coach'])
            ->chunkById(100, function ($meetings) use ($action, $window, $now, &$count): void {
                foreach ($meetings as $meeting) {
                    if ($action($meeting, $window, $now)) {
                        $count++;
                    }
                }
            });

        $this->info("{$window->label()}リマインダーを {$count} 件の面談に配信しました。");

        return self::SUCCESS;
    }
}
