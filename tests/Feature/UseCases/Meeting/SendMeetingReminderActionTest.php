<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\User;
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
        $meeting = $this->tomorrowMeeting();
        $action = app(SendMeetingReminderAction::class);

        $this->assertTrue($action($meeting, MeetingReminderWindow::Eve, now()));
        // 同じ候補(古いインスタンス)を別プロセスが処理しようとしても送らない
        $this->assertFalse($action($meeting, MeetingReminderWindow::Eve, now()));

        $this->assertSame(1, $meeting->student->notifications()->count());
        $this->assertSame(1, $meeting->coach->notifications()->count());
    }

    public function test_reminder_for_another_meeting_does_not_block_sending(): void
    {
        $meeting = $this->tomorrowMeeting();
        $another = Meeting::factory()->reserved()->forCoach($meeting->coach)->forStudent($meeting->student)
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 11:00:00')]);
        $action = app(SendMeetingReminderAction::class);

        $this->assertTrue($action($meeting, MeetingReminderWindow::Eve, now()));
        $this->assertTrue($action($another, MeetingReminderWindow::Eve, now()));

        $this->assertSame(2, $meeting->student->notifications()->count());
    }

    public function test_returns_false_and_leaves_no_record_when_all_sends_fail(): void
    {
        $meeting = $this->tomorrowMeeting();
        $meeting->student->update(['email' => 'not-an-email']);
        $meeting->coach->update(['email' => 'also-not-an-email']);

        $this->assertFalse(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve, now()));

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_meeting_canceled_after_selection_is_not_notified(): void
    {
        Notification::fake();
        $meeting = $this->tomorrowMeeting();
        // 候補取得後〜処理前にキャンセルされた(手元のインスタンスは reserved のまま)
        Meeting::query()->whereKey($meeting->id)->update(['status' => MeetingStatus::Canceled->value, 'canceled_at' => now()]);

        $this->assertFalse(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve, now()));

        Notification::assertNothingSent();
    }

    public function test_meeting_outside_window_is_not_notified(): void
    {
        Notification::fake();
        $meeting = $this->tomorrowMeeting();

        // 翌日 10:00 の面談は、今(18:00)の時点では 1 時間前の対象ではない
        $this->assertFalse(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::OneHourBefore, now()));

        Notification::assertNothingSent();
    }
}
