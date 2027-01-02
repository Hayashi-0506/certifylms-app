<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\GoogleCalendarCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 面談予約(空き枠・予約・キャンセル)と Google カレンダー連携の結合。
 */
#[Group('external-api')]
class GoogleCalendarMeetingTest extends TestCase
{
    use RefreshDatabase;

    private FakeGoogleCalendarClient $google;

    private Certification $certification;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    private Carbon $monday;

    protected function setUp(): void
    {
        parent::setUp();

        $this->google = new FakeGoogleCalendarClient;
        $this->google->busy = [];
        $this->app->instance(GoogleCalendarClient::class, $this->google);

        $this->admin = User::factory()->admin()->create();
        $this->certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
        $this->student = User::factory()->student()->inProgress()->create(['name' => '受講 花子', 'max_meetings' => 5]);
        $this->enrollment = Enrollment::factory()->for($this->student, 'user')->for($this->certification)->learning()->create();
        $this->monday = now()->startOfDay()->next(Carbon::MONDAY);
    }

    private function coachWithSlots(bool $connected, string $name = '指導 太郎'): User
    {
        $coach = User::factory()->coach()->inProgress()->create([
            'name' => $name,
            'meeting_url' => 'https://meet.example.com/'.Str::random(8),
        ]);
        $this->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $this->admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        // 月曜 09:00〜12:00(09 / 10 / 11 時の 3 枠)
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();

        if ($connected) {
            GoogleCalendarCredential::factory()->forCoach($coach)->create();
        }

        return $coach;
    }

    private function googleBusy(User $coach, string $from, string $to): void
    {
        $this->google->busy[$coach->id][] = [
            'start' => CarbonImmutable::parse($this->monday->format('Y-m-d').' '.$from),
            'end' => CarbonImmutable::parse($this->monday->format('Y-m-d').' '.$to),
        ];
    }

    /**
     * @return array<string, int> 'H:i' => 予約可能なコーチ数
     */
    private function fetchSlots(): array
    {
        $response = $this->actingAs($this->student)
            ->getJson(route('meetings.availability', [$this->enrollment, 'date' => $this->monday->toDateString()]))
            ->assertOk();

        return collect($response->json('slots'))
            ->mapWithKeys(fn (array $slot) => [Carbon::parse($slot['slot_start'])->format('H:i') => $slot['available_coach_count']])
            ->all();
    }

    private function reserve(string $time): TestResponse
    {
        return $this->actingAs($this->student)->post(route('meetings.store', $this->enrollment), [
            'scheduled_at' => $this->monday->format('Y-m-d').'T'.$time.':00',
            'topic' => '午後の過去問の進め方',
        ]);
    }

    // ---- 空き枠 ----

    public function test_slots_exclude_times_with_google_calendar_events_for_connected_coach(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $this->googleBusy($coach, '10:15', '10:45'); // 10 時台の一部だけでも重なれば外す

        $this->assertSame(['09:00' => 1, '11:00' => 1], $this->fetchSlots());
    }

    public function test_event_touching_slot_boundary_does_not_exclude_slot(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $this->googleBusy($coach, '08:00', '09:00'); // 09:00 ちょうどに終わる予定
        $this->googleBusy($coach, '12:00', '13:00'); // 12:00 ちょうどに始まる予定

        $this->assertSame(['09:00' => 1, '10:00' => 1, '11:00' => 1], $this->fetchSlots());
    }

    public function test_not_connected_coach_uses_existing_availability(): void
    {
        $coach = $this->coachWithSlots(connected: false);
        $this->googleBusy($coach, '09:00', '12:00'); // 未連携なので Google の予定は関係ない

        $this->assertSame(['09:00' => 1, '10:00' => 1, '11:00' => 1], $this->fetchSlots());
        $this->assertSame(0, $this->google->busyCalls);
    }

    public function test_busy_connected_coach_is_excluded_from_coach_count_only(): void
    {
        $connected = $this->coachWithSlots(connected: true, name: '連携 コーチ');
        $this->coachWithSlots(connected: false, name: '未連携 コーチ');
        $this->googleBusy($connected, '10:00', '11:00');

        $this->assertSame(['09:00' => 2, '10:00' => 1, '11:00' => 2], $this->fetchSlots());
    }

    public function test_slots_fall_back_to_existing_availability_when_google_fails(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $this->googleBusy($coach, '10:00', '11:00');
        $this->google->failing = true;

        $this->assertSame(['09:00' => 1, '10:00' => 1, '11:00' => 1], $this->fetchSlots());
    }

    public function test_google_is_queried_once_per_coach_per_request(): void
    {
        $this->coachWithSlots(connected: true);

        $this->fetchSlots();

        $this->assertSame(1, $this->google->busyCalls);
    }

    // ---- 予約 ----

    public function test_reservation_registers_event_on_connected_coach_calendar(): void
    {
        $coach = $this->coachWithSlots(connected: true);

        $this->reserve('10:00')->assertRedirect();

        $meeting = Meeting::query()->sole();
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertNotNull($meeting->google_calendar_event_id);

        $event = $this->google->events[$meeting->google_calendar_event_id];
        $this->assertSame('【Certify LMS】受講 花子 さんとの面談', $event->summary);
        $this->assertTrue($event->start->equalTo($this->monday->copy()->setTime(10, 0)));
        $this->assertTrue($event->end->equalTo($this->monday->copy()->setTime(11, 0)));
        $this->assertSame($coach->meeting_url, $event->location);
        $this->assertStringContainsString('相談内容: 午後の過去問の進め方', $event->description);
        $this->assertStringContainsString('資格: 基本情報技術者試験', $event->description);
        $this->assertStringContainsString(route('meetings.show', $meeting), $event->description);
    }

    public function test_reservation_with_not_connected_coach_registers_nothing(): void
    {
        $this->coachWithSlots(connected: false);

        $this->reserve('10:00')->assertRedirect();

        $this->assertNull(Meeting::query()->sole()->google_calendar_event_id);
        $this->assertSame([], $this->google->events);
    }

    public function test_reservation_succeeds_even_if_event_registration_fails(): void
    {
        $this->coachWithSlots(connected: true);
        $this->google->failing = true;

        $this->reserve('10:00')
            ->assertRedirect()
            ->assertSessionHas('success', '面談を予約しました。');

        $meeting = Meeting::query()->sole();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertNull($meeting->google_calendar_event_id);
    }

    public function test_reservation_rejected_when_only_coach_is_busy_in_google(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $this->googleBusy($coach, '10:00', '11:00');

        $this->reserve('10:00')->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_reservation_assigns_coach_without_google_event(): void
    {
        // 予約が少ない(= 本来優先される)コーチでも、Google の予定とぶつかるなら割り当てない
        $busy = $this->coachWithSlots(connected: true, name: '予定あり コーチ');
        $free = $this->coachWithSlots(connected: false, name: '予定なし コーチ');
        Meeting::factory()->completed()->forCoach($free)->forStudent($this->student)->count(3)->sequence(
            fn ($seq) => ['scheduled_at' => now()->subDays($seq->index + 1)->setTime(9, 0)],
        )->create();
        $this->googleBusy($busy, '10:00', '11:00');

        $this->reserve('10:00')->assertRedirect();

        $this->assertSame($free->id, Meeting::query()->where('status', MeetingStatus::Reserved->value)->sole()->coach_id);
    }

    // ---- キャンセル ----

    private function reservedMeetingWithEvent(User $coach): Meeting
    {
        $this->reserve('10:00')->assertRedirect();

        return Meeting::query()->where('coach_id', $coach->id)->sole();
    }

    public function test_cancel_deletes_registered_event(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $meeting = $this->reservedMeetingWithEvent($coach);
        $eventId = $meeting->google_calendar_event_id;

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))->assertRedirect();

        $this->assertSame([$eventId], $this->google->deletedEventIds);
        $this->assertSame([], $this->google->events);
        $this->assertNull($meeting->fresh()->google_calendar_event_id);
    }

    public function test_cancel_by_coach_also_deletes_event(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $meeting = $this->reservedMeetingWithEvent($coach);

        $this->actingAs($coach)->post(route('meetings.cancel', $meeting))->assertRedirect();

        $this->assertCount(1, $this->google->deletedEventIds);
    }

    public function test_cancel_succeeds_even_if_event_deletion_fails(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $meeting = $this->reservedMeetingWithEvent($coach);
        $this->google->failing = true;

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertNotNull($meeting->fresh()->google_calendar_event_id);
    }

    public function test_cancel_after_coach_disconnected_does_not_call_google(): void
    {
        $coach = $this->coachWithSlots(connected: true);
        $meeting = $this->reservedMeetingWithEvent($coach);
        $this->actingAs($coach)->delete(route('settings.google-calendar.destroy'))->assertRedirect();

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))->assertRedirect();

        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertSame([], $this->google->deletedEventIds);
    }

    public function test_cancel_meeting_without_event_does_not_call_google(): void
    {
        // 連携前に成立していた予約(イベント未登録)
        $coach = $this->coachWithSlots(connected: false);
        $this->reserve('10:00')->assertRedirect();
        GoogleCalendarCredential::factory()->forCoach($coach)->create();
        $meeting = Meeting::query()->sole();

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))->assertRedirect();

        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertSame([], $this->google->deletedEventIds);
    }
}
