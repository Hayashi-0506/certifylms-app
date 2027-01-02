<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Notifications\MeetingReservedNotification;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\MeetingTestHelpers;
use Tests\TestCase;

#[Group('external-api')]
class StoreActionTest extends TestCase
{
    use MeetingTestHelpers;
    use RefreshDatabase;

    private FakeGoogleCalendarClient $google;

    private Certification $certification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->google = $this->fakeGoogleCalendar();
        $this->certification = Certification::factory()->published()->create();
    }

    public function test_reserves_meeting_and_consumes_quota(): void
    {
        $coach = $this->bookableCoach($this->certification);
        $enrollment = $this->learningEnrollment($this->certification, maxMeetings: 3);

        $meeting = app(StoreAction::class)($enrollment, $this->nextMonday(10), '過去問の進め方');

        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($enrollment->id, $meeting->enrollment_id);
        $this->assertSame($enrollment->user_id, $meeting->student_id);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame('過去問の進め方', $meeting->topic);
        $this->assertSame($coach->meeting_url, $meeting->meeting_url_snapshot);
        $this->assertTrue($meeting->scheduled_at->equalTo($this->nextMonday(10)));

        $consumed = MeetingQuotaTransaction::query()->where('related_meeting_id', $meeting->id)->sole();
        $this->assertSame(MeetingQuotaTransactionType::Consumed, $consumed->type);
        $this->assertSame($consumed->id, $meeting->meeting_quota_transaction_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($enrollment->user));
    }

    public function test_assigns_available_coach_with_fewest_completed_meetings(): void
    {
        // Arrange: 実績 0 件だが予約済みのコーチ / 実績 1 件 / 実績 2 件
        $scheduledAt = $this->nextMonday(10);
        $booked = $this->bookableCoach($this->certification);
        Meeting::factory()->reserved()->forCoach($booked)->create(['scheduled_at' => $scheduledAt]);
        $busy = $this->bookableCoach($this->certification);
        $expected = $this->bookableCoach($this->certification);
        foreach ([[$busy, 3], [$busy, 4], [$expected, 3]] as [$coach, $daysAgo]) {
            Meeting::factory()->completed()->forCoach($coach)->create(['scheduled_at' => now()->subDays($daysAgo)]);
        }

        $meeting = app(StoreAction::class)($this->learningEnrollment($this->certification), $scheduledAt, '相談');

        $this->assertSame($expected->id, $meeting->coach_id);
    }

    public function test_notifies_coach_and_registers_google_event(): void
    {
        Notification::fake();
        $coach = $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification);

        $meeting = app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談');

        Notification::assertSentToTimes($coach, MeetingReservedNotification::class, 1);
        Notification::assertNotSentTo($enrollment->user, MeetingReservedNotification::class);
        $this->assertSame([$meeting->fresh()->google_calendar_event_id], array_keys($this->google->events));
    }

    public function test_rejects_when_quota_is_insufficient(): void
    {
        $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification, maxMeetings: 0);

        $this->assertReservationFails(
            InsufficientMeetingQuotaException::class,
            fn () => app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談'),
        );
    }

    public function test_rejects_time_out_of_availability(): void
    {
        $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification);

        $this->assertReservationFails(
            MeetingOutOfAvailabilityException::class,
            fn () => app(StoreAction::class)($enrollment, $this->nextMonday(15), '相談'),
        );
    }

    public function test_rejects_when_slot_is_taken_just_before_insert(): void
    {
        // Arrange: 空き判定の後・INSERT の直前に、別の予約が先に入った状態を作る
        $coach = $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification);
        $raced = false;
        Meeting::creating(function () use (&$raced, $coach) {
            if (! $raced) {
                $raced = true;
                Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => $this->nextMonday(10)]);
            }
        });

        $this->assertReservationFails(
            MeetingNoAvailableCoachException::class,
            fn () => app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談'),
        );
        $this->assertTrue($raced);
    }

    public function test_rolls_back_meeting_when_quota_consumption_fails(): void
    {
        $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification);
        MeetingQuotaTransaction::creating(fn () => throw new RuntimeException('消費の記録に失敗'));

        $this->assertReservationFails(
            RuntimeException::class,
            fn () => app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談'),
        );
    }

    public function test_notification_and_google_event_run_only_after_commit(): void
    {
        $this->bookableCoach($this->certification, googleConnected: true);
        $enrollment = $this->learningEnrollment($this->certification);

        // 外側のトランザクションがロールバックされれば、予約も外部への連携も残らない
        DB::beginTransaction();
        app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談');
        $this->assertSame([], $this->google->events);
        DB::rollBack();
        $this->assertNothingReserved();

        // コミットされたときに、トランザクションの外で実行される
        $baseLevel = DB::transactionLevel();
        $levels = [];
        Meeting::updated(function (Meeting $meeting) use (&$levels) {
            if ($meeting->wasChanged('google_calendar_event_id')) {
                $levels['google'] = DB::transactionLevel();
            }
        });
        Event::listen('eloquent.created: Illuminate\Notifications\DatabaseNotification', function () use (&$levels) {
            $levels['notification'] = DB::transactionLevel();
        });

        app(StoreAction::class)($enrollment, $this->nextMonday(10), '相談');

        $this->assertSame(['google' => $baseLevel, 'notification' => $baseLevel], $levels);
    }

    public function test_reservation_stays_when_google_fails(): void
    {
        $this->bookableCoach($this->certification, googleConnected: true);
        $this->google->failing = true;

        $meeting = app(StoreAction::class)($this->learningEnrollment($this->certification), $this->nextMonday(10), '相談');

        $this->assertDatabaseHas('meetings', ['id' => $meeting->id, 'google_calendar_event_id' => null]);
        $this->assertDatabaseCount('notifications', 1);
    }

    /**
     * 予約が指定の例外で失敗し、予約・面談回数の消費・通知・Google の予定のどれも残らないことを確認する。
     *
     * @param class-string<\Throwable> $exception
     */
    private function assertReservationFails(string $exception, callable $reserve): void
    {
        try {
            $reserve();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertNothingReserved();

            return;
        }

        $this->fail("{$exception} が発生しなかった");
    }

    private function assertNothingReserved(): void
    {
        $this->assertDatabaseCount('meetings', 0);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], $this->google->events);
    }
}
