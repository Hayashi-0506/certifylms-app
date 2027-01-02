<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\GoogleCalendarCredential;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Notifications\MeetingCanceledNotification;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\MeetingTestHelpers;
use Tests\TestCase;

#[Group('external-api')]
class CancelActionTest extends TestCase
{
    use MeetingTestHelpers;
    use RefreshDatabase;

    private FakeGoogleCalendarClient $google;

    private User $student;

    private User $coach;

    private Meeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();

        // 付与 3 回のうち 1 回を消費し、Google カレンダーにも登録済みの面談
        $this->google = $this->fakeGoogleCalendar();
        $this->student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $this->coach = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($this->coach)->create();
        $this->meeting = $this->reservedMeeting($this->student, $this->coach);
        $this->meeting->update(['google_calendar_event_id' => 'event-1']);
    }

    #[DataProvider('actorProvider')]
    public function test_cancels_and_refunds_to_student_and_notifies_the_other_party(string $actorRole): void
    {
        Notification::fake();
        [$actor, $other] = $actorRole === 'student'
            ? [$this->student, $this->coach]
            : [$this->coach, $this->student];

        $result = app(CancelAction::class)($this->meeting, $actor);

        $this->assertSame(MeetingStatus::Canceled, $result->status);
        $this->assertSame($actor->id, $result->canceled_by_user_id);
        $this->assertNotNull($result->canceled_at);

        $refund = MeetingQuotaTransaction::query()->where('type', MeetingQuotaTransactionType::Refunded->value)->sole();
        $this->assertSame($this->student->id, $refund->user_id);
        $this->assertSame($this->meeting->id, $refund->related_meeting_id);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($this->student));

        Notification::assertSentToTimes($other, MeetingCanceledNotification::class, 1);
        Notification::assertNotSentTo($actor, MeetingCanceledNotification::class);
        $this->assertSame(['event-1'], $this->google->deletedEventIds);
        $this->assertNull($this->meeting->fresh()->google_calendar_event_id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actorProvider(): array
    {
        return [
            '受講生がキャンセル' => ['student'],
            'コーチがキャンセル' => ['coach'],
        ];
    }

    public function test_rejects_meeting_already_canceled_by_another_request(): void
    {
        // 手元のモデルは reserved のまま、DB だけ先にキャンセルされた状態
        Meeting::query()->whereKey($this->meeting->id)->update(['status' => MeetingStatus::Canceled->value]);

        $this->assertCancelFails(MeetingStatusTransitionException::class, MeetingStatus::Canceled);
    }

    public function test_rejects_meeting_already_started(): void
    {
        $this->meeting->update(['scheduled_at' => now()->subMinutes(10)]);

        $this->assertCancelFails(MeetingAlreadyStartedException::class, MeetingStatus::Reserved);
    }

    public function test_rolls_back_cancel_when_refund_fails(): void
    {
        MeetingQuotaTransaction::creating(fn () => throw new RuntimeException('返却の記録に失敗'));

        $this->assertCancelFails(RuntimeException::class, MeetingStatus::Reserved);
    }

    public function test_notification_and_google_event_run_only_after_commit(): void
    {
        // 外側のトランザクションがロールバックされれば、キャンセルも外部への連携も残らない
        DB::beginTransaction();
        app(CancelAction::class)($this->meeting, $this->student);
        $this->assertSame([], $this->google->deletedEventIds);
        DB::rollBack();
        $this->assertNothingCanceled(MeetingStatus::Reserved);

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

        app(CancelAction::class)($this->meeting, $this->student);

        $this->assertSame(['google' => $baseLevel, 'notification' => $baseLevel], $levels);
    }

    public function test_cancel_stays_when_google_fails(): void
    {
        $this->google->failing = true;

        $result = app(CancelAction::class)($this->meeting, $this->student);

        $this->assertSame(MeetingStatus::Canceled, $result->fresh()->status);
        $this->assertDatabaseCount('notifications', 1);
    }

    /**
     * キャンセルが指定の例外で失敗し、返却・通知・Google の予定の削除のどれも行われないことを確認する。
     *
     * @param class-string<\Throwable> $exception
     */
    private function assertCancelFails(string $exception, MeetingStatus $statusAfter): void
    {
        try {
            app(CancelAction::class)($this->meeting, $this->student);
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertNothingCanceled($statusAfter);

            return;
        }

        $this->fail("{$exception} が発生しなかった");
    }

    private function assertNothingCanceled(MeetingStatus $statusAfter): void
    {
        $this->assertSame($statusAfter, $this->meeting->fresh()->status);
        $this->assertDatabaseMissing('meeting_quota_transactions', ['type' => MeetingQuotaTransactionType::Refunded->value]);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], $this->google->deletedEventIds);
    }
}
