<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\GoogleCalendarCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * 面談 Action のテスト用に、予約できるコーチ・予約済みの面談・Google カレンダーの差し替えを用意するヘルパー。
 */
trait MeetingTestHelpers
{
    /**
     * 資格の担当で、月曜 09:00〜12:00(3 枠)に予約できるコーチを作る。
     */
    private function bookableCoach(Certification $certification, bool $googleConnected = false): User
    {
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/'.Str::random(8),
        ]);
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();

        if ($googleConnected) {
            GoogleCalendarCredential::factory()->forCoach($coach)->create();
        }

        return $coach;
    }

    private function learningEnrollment(Certification $certification, int $maxMeetings = 3): Enrollment
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => $maxMeetings]);

        return Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
    }

    /**
     * 面談回数を 1 回消費して予約済みになった面談を作る。
     */
    private function reservedMeeting(User $student, User $coach, ?Carbon $scheduledAt = null): Meeting
    {
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => $scheduledAt ?? now()->addDays(3)->startOfHour(),
        ]);
        $transaction = app(ConsumeQuotaAction::class)($student, $meeting->id);
        $meeting->update(['meeting_quota_transaction_id' => $transaction->id]);

        return $meeting;
    }

    /**
     * 次の月曜(未来)の指定時刻。
     */
    private function nextMonday(int $hour): Carbon
    {
        return now()->startOfDay()->next(Carbon::MONDAY)->setTime($hour, 0);
    }

    private function fakeGoogleCalendar(): FakeGoogleCalendarClient
    {
        $google = new FakeGoogleCalendarClient;
        $google->busy = [];
        $this->app->instance(GoogleCalendarClient::class, $google);

        return $google;
    }
}
