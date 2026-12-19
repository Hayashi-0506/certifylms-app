<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use App\UseCases\Meeting\SendMeetingReminderAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * SendMeetingReminderAction の冪等性(同じ面談・同じタイミングには 1 回だけ)と、直前の状態再確認を検証する。
 */
class SendMeetingReminderActionTest extends TestCase
{
    use RefreshDatabase;

    private function tomorrowMeeting(): Meeting
    {
        $this->travelTo(Carbon::parse('2026-12-20 18:00:00'));

        return Meeting::factory()->reserved()
            ->forCoach(User::factory()->coach()->inProgress()->create())
            ->forStudent(User::factory()->student()->inProgress()->create())
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 10:00:00')]);
    }

    public function test_second_call_for_same_window_does_nothing(): void
    {
        Notification::fake();
        $meeting = $this->tomorrowMeeting();
        $action = app(SendMeetingReminderAction::class);

        $this->assertTrue($action($meeting, MeetingReminderWindow::Eve));
        // 同じ候補(古いインスタンス)を別プロセスが処理しようとしても送らない
        $this->assertFalse($action($meeting, MeetingReminderWindow::Eve));

        Notification::assertSentToTimes($meeting->student, MeetingReminderNotification::class, 1);
        Notification::assertSentToTimes($meeting->coach, MeetingReminderNotification::class, 1);
        $this->assertDatabaseCount('meeting_reminders', 1);
    }

    public function test_meeting_canceled_after_selection_is_not_notified(): void
    {
        Notification::fake();
        $meeting = $this->tomorrowMeeting();
        // 候補取得後〜処理前にキャンセルされた(手元のインスタンスは reserved のまま)
        Meeting::query()->whereKey($meeting->id)->update(['status' => MeetingStatus::Canceled->value, 'canceled_at' => now()]);

        $this->assertFalse(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve));

        Notification::assertNothingSent();
        $this->assertDatabaseCount('meeting_reminders', 0);
    }

    public function test_meeting_outside_window_is_not_notified(): void
    {
        Notification::fake();
        $meeting = $this->tomorrowMeeting();

        // 翌日 10:00 の面談は、今(18:00)の時点では 1 時間前の対象ではない
        $this->assertFalse(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::OneHourBefore));

        Notification::assertNothingSent();
    }
}
