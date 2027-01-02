<?php

declare(strict_types=1);

namespace Tests\Unit\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Models\GoogleCalendarCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use App\Services\GoogleCalendar\GoogleCalendarSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 面談機能の窓口になる GoogleCalendarSyncService を、GoogleCalendarClient(カレンダー操作の単位)を Mockery で差し替えて検証する。
 *
 * Google へ何を何回依頼するかと、失敗したとき(通信エラー・トークンの更新失敗など)のフォールバックを確かめる。
 * google/apiclient との HTTP のやり取りは GoogleApiCalendarClientTest で確かめる。
 */
#[Group('external-api')]
class GoogleCalendarSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    private GoogleCalendarClient&MockInterface $google;

    private GoogleCalendarSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->google = $this->mock(GoogleCalendarClient::class);
        $this->service = new GoogleCalendarSyncService($this->google);
    }

    private function connectedCoach(): User
    {
        $coach = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($coach)->create();

        return $coach;
    }

    /**
     * 失敗が report() でログに残ることを期待する。
     */
    private function expectReported(GoogleCalendarException $exception): void
    {
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with($exception);
    }

    public function test_busy_intervals_are_requested_once_per_coach_and_day(): void
    {
        $coach = $this->connectedCoach();
        $day = CarbonImmutable::parse('2026-12-21');
        $busy = [['start' => $day->setTime(10, 0), 'end' => $day->setTime(11, 0)]];
        foreach ([[$day, $busy], [$day->addDay(), []]] as [$date, $intervals]) {
            $this->google->shouldReceive('busyIntervals')
                ->once()
                ->withArgs(fn ($credential, $from, $to) => $credential->user_id === $coach->id
                    && $from->equalTo($date)
                    && $to->equalTo($date->addDay()))
                ->andReturn($intervals);
        }

        $this->assertTrue($this->service->isBusy($coach, $day->setTime(10, 0), $day->setTime(11, 0)));
        $this->assertFalse($this->service->isBusy($coach, $day->setTime(11, 0), $day->setTime(12, 0)));
        $this->assertFalse($this->service->isBusy($coach, $day->addDay()->setTime(10, 0), $day->addDay()->setTime(11, 0)));
    }

    public function test_failure_for_one_coach_falls_back_without_affecting_others(): void
    {
        $failing = $this->connectedCoach();
        $healthy = $this->connectedCoach();
        $ten = CarbonImmutable::parse('2026-12-21 10:00');
        $exception = new GoogleCalendarException('Google のアクセストークンを更新できませんでした: invalid_grant');
        $this->google->shouldReceive('busyIntervals')
            ->once()
            ->withArgs(fn ($credential) => $credential->user_id === $failing->id)
            ->andThrow($exception);
        $this->google->shouldReceive('busyIntervals')
            ->once()
            ->withArgs(fn ($credential) => $credential->user_id === $healthy->id)
            ->andReturn([['start' => $ten, 'end' => $ten->addHour()]]);
        $this->expectReported($exception);

        $this->assertFalse($this->service->isBusy($failing, $ten, $ten->addHour()));
        // 失敗した結果も覚えておき、障害中に枠の数だけ問い合わせない
        $this->assertFalse($this->service->isBusy($failing, $ten->addHour(), $ten->addHours(2)));
        $this->assertTrue($this->service->isBusy($healthy, $ten, $ten->addHour()));
    }

    public function test_google_is_never_called_for_not_connected_coach(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->create(['google_calendar_event_id' => 'evt-old']);
        $this->google->shouldNotReceive('busyIntervals');
        $this->google->shouldNotReceive('insertEvent');
        $this->google->shouldNotReceive('deleteEvent');

        $this->assertSame([], $this->service->busyIntervalsOn($coach, now()));
        $this->service->createEventFor($meeting);
        $this->service->deleteEventFor($meeting);
    }

    public function test_created_event_id_is_saved_and_event_is_not_registered_twice(): void
    {
        $coach = $this->connectedCoach();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->create();
        $this->google->shouldReceive('insertEvent')
            ->once()
            ->withArgs(fn (GoogleCalendarCredential $credential, GoogleCalendarEvent $event) => $credential->user_id === $coach->id
                && $event->start->equalTo($meeting->scheduled_at)
                && $event->end->equalTo($meeting->scheduled_at->copy()->addHour()))
            ->andReturn('evt-new');

        $this->service->createEventFor($meeting);
        $this->service->createEventFor($meeting);

        $this->assertSame('evt-new', $meeting->fresh()->google_calendar_event_id);
    }

    public function test_failure_to_create_event_is_reported_and_leaves_no_event_id(): void
    {
        $meeting = Meeting::factory()->reserved()->forCoach($this->connectedCoach())->create();
        $exception = new GoogleCalendarException('Google カレンダーへ予定を登録できませんでした。');
        $this->google->shouldReceive('insertEvent')->once()->andThrow($exception);
        $this->expectReported($exception);

        $this->service->createEventFor($meeting);

        $this->assertNull($meeting->fresh()->google_calendar_event_id);
    }

    public function test_deleted_event_id_is_cleared_and_not_deleted_twice(): void
    {
        $meeting = Meeting::factory()->canceled()->forCoach($this->connectedCoach())->create(['google_calendar_event_id' => 'evt-1']);
        $this->google->shouldReceive('deleteEvent')->once()->withArgs(fn ($credential, string $eventId) => $eventId === 'evt-1');

        $this->service->deleteEventFor($meeting);
        $this->service->deleteEventFor($meeting);

        $this->assertNull($meeting->fresh()->google_calendar_event_id);
    }

    public function test_failure_to_delete_event_is_reported_and_keeps_event_id(): void
    {
        $meeting = Meeting::factory()->canceled()->forCoach($this->connectedCoach())->create(['google_calendar_event_id' => 'evt-1']);
        $exception = new GoogleCalendarException('Google カレンダーの予定を削除できませんでした。');
        $this->google->shouldReceive('deleteEvent')->once()->andThrow($exception);
        $this->expectReported($exception);

        $this->service->deleteEventFor($meeting);

        $this->assertSame('evt-1', $meeting->fresh()->google_calendar_event_id);
    }
}
