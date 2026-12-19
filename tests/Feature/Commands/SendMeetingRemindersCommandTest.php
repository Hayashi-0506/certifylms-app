<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\MeetingReminder;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * notifications:send-meeting-reminders(前日 / 1 時間前)の配信対象・配信内容・重複配信防止・スケジュール登録を検証する。
 */
class SendMeetingRemindersCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026/12/20(日) 18:00 を「今」とする
        $this->travelTo(Carbon::parse('2026-12-20 18:00:00'));
        $this->coach = User::factory()->coach()->inProgress()->create(['name' => '指導 太郎']);
        $this->student = User::factory()->student()->inProgress()->create(['name' => '受講 花子']);
    }

    private function meetingAt(string $scheduledAt, ?User $coach = null, ?User $student = null): Meeting
    {
        return Meeting::factory()->reserved()
            ->forCoach($coach ?? $this->coach)
            ->forStudent($student ?? $this->student)
            ->create(['scheduled_at' => Carbon::parse($scheduledAt), 'topic' => '過去問の進め方']);
    }

    public function test_eve_notifies_both_parties_of_tomorrows_meetings(): void
    {
        Notification::fake();
        $tomorrowMorning = $this->meetingAt('2026-12-21 00:00:00');
        $tomorrowNight = $this->meetingAt('2026-12-21 23:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->expectsOutput('前日リマインダーを 2 件の面談に配信しました。')
            ->assertExitCode(0);

        foreach ([$tomorrowMorning, $tomorrowNight] as $meeting) {
            foreach ([$this->student, $this->coach] as $recipient) {
                Notification::assertSentTo(
                    $recipient,
                    MeetingReminderNotification::class,
                    function (MeetingReminderNotification $notification, array $channels) use ($meeting, $recipient) {
                        $data = $notification->toArray($recipient);

                        return $notification->meeting->is($meeting)
                            && $notification->window === MeetingReminderWindow::Eve
                            && $channels === ['database', 'mail']
                            && $data['notification_type'] === 'meeting_reminder'
                            && $data['url'] === '/meetings/'.$meeting->id;
                    },
                );
            }
            $this->assertDatabaseHas('meeting_reminders', ['meeting_id' => $meeting->id, 'window' => 'eve']);
        }
    }

    public function test_eve_ignores_meetings_outside_tomorrow_and_not_reserved(): void
    {
        Notification::fake();
        $this->meetingAt('2026-12-20 20:00:00'); // 今日(まだ未開始)
        $this->meetingAt('2026-12-22 00:00:00'); // 明後日
        Meeting::factory()->canceled()->forCoach($this->coach)->forStudent($this->student)
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 10:00:00')]);
        Meeting::factory()->forCoach($this->coach)->forStudent($this->student)
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 11:00:00'), 'status' => MeetingStatus::Completed->value]);

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->expectsOutput('前日リマインダーを 0 件の面談に配信しました。')
            ->assertExitCode(0);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('meeting_reminders', 0);
    }

    public function test_one_hour_before_notifies_meetings_starting_within_60_minutes(): void
    {
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-20 13:00:00'));
        $due = $this->meetingAt('2026-12-20 14:00:00');
        $this->meetingAt('2026-12-20 13:00:00'); // ちょうど開始(もう始まっている)
        $this->meetingAt('2026-12-20 12:00:00'); // 開始済み
        $this->meetingAt('2026-12-20 15:00:00'); // 2 時間後
        Meeting::factory()->canceled()->forCoach($this->coach)->forStudent($this->student)
            ->create(['scheduled_at' => Carbon::parse('2026-12-20 13:30:00')]);

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])
            ->expectsOutput('1 時間前リマインダーを 1 件の面談に配信しました。')
            ->assertExitCode(0);

        foreach ([$this->student, $this->coach] as $recipient) {
            Notification::assertSentToTimes($recipient, MeetingReminderNotification::class, 1);
            Notification::assertSentTo(
                $recipient,
                MeetingReminderNotification::class,
                fn (MeetingReminderNotification $n) => $n->meeting->is($due) && $n->window === MeetingReminderWindow::OneHourBefore,
            );
        }
        $this->assertSame(1, MeetingReminder::query()->count());
    }

    public function test_one_hour_before_picks_up_meeting_missed_by_previous_run(): void
    {
        Notification::fake();
        // 13:00 の起動が失敗し、13:15 の起動で 14:00 の面談を拾うケース
        $this->travelTo(Carbon::parse('2026-12-20 13:15:00'));
        $meeting = $this->meetingAt('2026-12-20 14:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])->assertExitCode(0);

        Notification::assertSentTo($this->student, MeetingReminderNotification::class, fn ($n) => $n->meeting->is($meeting));
    }

    public function test_rerun_does_not_send_duplicate_notifications(): void
    {
        $meeting = $this->meetingAt('2026-12-21 10:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertExitCode(0);
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->expectsOutput('前日リマインダーを 0 件の面談に配信しました。')
            ->assertExitCode(0);

        // アプリ内通知は受講生・コーチに 1 件ずつだけ
        $this->assertSame(1, $this->student->notifications()->count());
        $this->assertSame(1, $this->coach->notifications()->count());
        $this->assertSame('meeting_reminder', $this->student->notifications()->first()->data['notification_type']);
        $this->assertSame(1, MeetingReminder::query()->where('meeting_id', $meeting->id)->count());
    }

    public function test_eve_and_one_hour_before_are_sent_independently(): void
    {
        Notification::fake();
        $meeting = $this->meetingAt('2026-12-21 10:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertExitCode(0);
        $this->travelTo(Carbon::parse('2026-12-21 09:00:00'));
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])->assertExitCode(0);

        Notification::assertSentToTimes($this->student, MeetingReminderNotification::class, 2);
        Notification::assertSentToTimes($this->coach, MeetingReminderNotification::class, 2);
        $this->assertEqualsCanonicalizing(
            ['eve', 'one_hour_before'],
            MeetingReminder::query()->where('meeting_id', $meeting->id)->pluck('window')->map->value->all(),
        );
    }

    public function test_meeting_already_marked_as_sent_is_skipped(): void
    {
        Notification::fake();
        $meeting = $this->meetingAt('2026-12-21 10:00:00');
        MeetingReminder::factory()->forMeeting($meeting)->window(MeetingReminderWindow::Eve)->create();

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_ineligible_recipients_are_skipped(): void
    {
        Notification::fake();
        $graduated = User::factory()->student()->graduated()->create();
        $withdrawn = User::factory()->student()->withdrawn()->create();
        $this->meetingAt('2026-12-21 10:00:00', student: $graduated);
        $this->meetingAt('2026-12-21 11:00:00', student: $withdrawn);

        $deletedCoach = User::factory()->coach()->inProgress()->create();
        $this->meetingAt('2026-12-21 12:00:00', coach: $deletedCoach);
        $deletedCoach->delete();

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertExitCode(0);

        Notification::assertNotSentTo($graduated, MeetingReminderNotification::class);
        Notification::assertNotSentTo($withdrawn, MeetingReminderNotification::class);
        Notification::assertNotSentTo($deletedCoach, MeetingReminderNotification::class);
        // 相手方(受講中のコーチ / 受講生)には届く
        Notification::assertSentToTimes($this->coach, MeetingReminderNotification::class, 2);
        Notification::assertSentToTimes($this->student, MeetingReminderNotification::class, 1);
    }

    public function test_processes_all_meetings_across_chunks(): void
    {
        Notification::fake();
        // 1 チャンク(100 件)を超える件数。コーチごとに (coach_id, scheduled_at) が重複しないよう分ける
        $coaches = User::factory()->coach()->inProgress()->count(7)->create();
        foreach ($coaches as $coach) {
            foreach (range(0, 22) as $hour) {
                $this->meetingAt(sprintf('2026-12-21 %02d:00:00', $hour), coach: $coach);
            }
        }

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->expectsOutput('前日リマインダーを 161 件の面談に配信しました。')
            ->assertExitCode(0);

        $this->assertDatabaseCount('meeting_reminders', 161);
    }

    public function test_invalid_or_missing_window_fails_without_sending(): void
    {
        Notification::fake();
        $this->meetingAt('2026-12-21 10:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'tomorrow'])
            ->expectsOutput('--window には eve / one_hour_before のいずれかを指定してください。')
            ->assertExitCode(2);
        $this->artisan('notifications:send-meeting-reminders')->assertExitCode(2);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('meeting_reminders', 0);
    }

    public function test_both_windows_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn (Event $event) => [(string) $event->command => $event->expression]);

        $eve = $events->first(fn ($expression, $command) => str_ends_with($command, 'notifications:send-meeting-reminders --window=eve'), false);
        $oneHour = $events->first(fn ($expression, $command) => str_ends_with($command, 'notifications:send-meeting-reminders --window=one_hour_before'), false);

        $this->assertSame('0 18 * * *', $eve);
        $this->assertSame('*/15 * * * *', $oneHour);
    }
}
