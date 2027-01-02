<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Enums\UserRole;
use App\Events\CertificationCoachAttached;
use App\Jobs\DispatchAnnouncementJob;
use App\Listeners\SyncChatMembersOnCoachAssignmentChanged;
use App\Mail\InvitationMail;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Invitation;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Services\NotificationDispatcher;
use App\UseCases\Auth\IssueInvitationAction;
use App\UseCases\CertificationCoachAssignment\AttachAction;
use App\UseCases\Meeting\SendMeetingReminderAction;
use App\UseCases\QaReply\StoreAction;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * 通知・メールがキュー(database ドライバ)に積まれ、worker が送ることを、jobs / failed_jobs テーブルと worker を実際に使って検証する。
 */
class QueuedDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
    }

    private function runWorker(): void
    {
        // 全テストを 1 プロセスで流すと既定の上限(128MB)を超え、ワーカーが 1 件で止まってしまうため上限を上げる
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);
    }

    private function sentMails(): Collection
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }

    /**
     * メールサーバーが応答しない状態を作る。
     */
    private function breakMailServer(): void
    {
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('メールサーバーに接続できません');
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    }

    private function restoreMailServer(): void
    {
        config(['mail.default' => 'array']);
    }

    private function tomorrowMeeting(): Meeting
    {
        $this->travelTo(Carbon::parse('2026-12-20 18:00:00'));

        return Meeting::factory()->reserved()
            ->forCoach(User::factory()->coach()->inProgress()->create())
            ->forStudent(User::factory()->student()->inProgress()->create())
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 10:00:00')]);
    }

    public function test_request_only_enqueues_and_worker_delivers(): void
    {
        $author = User::factory()->student()->inProgress()->create();
        $replier = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($author)->create();

        $this->actingAs($replier)->post(route('qa-board.replies.store', $thread), ['body' => '回答します'])->assertRedirect();

        // アプリ内通知とメールで 1 件ずつ。リクエストの中ではまだ何も送らない
        $this->assertDatabaseCount('jobs', 2);
        $this->assertSame(0, $author->notifications()->count());
        $this->assertCount(0, $this->sentMails());

        $this->runWorker();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame('qa_reply_received', $author->notifications()->sole()->data['notification_type']);
        $this->assertCount(1, $this->sentMails());
    }

    public function test_nothing_is_enqueued_when_transaction_rolls_back(): void
    {
        $author = User::factory()->student()->inProgress()->create();
        $replier = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($author)->create();
        $admin = User::factory()->admin()->create();
        $enqueuedBeforeCommit = null;

        try {
            DB::transaction(function () use ($thread, $replier, $admin, &$enqueuedBeforeCommit): void {
                app(StoreAction::class)($thread, $replier, ['body' => '回答します']);
                app(IssueInvitationAction::class)('rollback@example.test', UserRole::Coach, null, $admin);

                $enqueuedBeforeCommit = DB::table('jobs')->count();

                throw new RuntimeException('ロールバック');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $enqueuedBeforeCommit, 'コミット前にキューへ積まれています');
        $this->assertDatabaseCount('qa_replies', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_mail_failure_is_retried_with_increasing_wait_then_recorded_and_can_be_retried(): void
    {
        $this->freezeSecond();
        $user = User::factory()->student()->inProgress()->create();
        app(NotificationDispatcher::class)->send($user, new QaReplyReceivedNotification(QaReply::factory()->create()));
        $this->breakMailServer();

        foreach ([30, 120, 600] as $i => $wait) {
            $this->runWorker();

            $job = DB::table('jobs')->sole();
            $this->assertSame($i + 1, $job->attempts);
            $this->assertSame(now()->timestamp + $wait, $job->available_at, "{$wait} 秒後に再試行する");
            $this->assertDatabaseCount('failed_jobs', 0);

            $this->travel($wait)->seconds();
        }
        $this->runWorker();

        // 4 回目も失敗したので、失敗ジョブとして残る。アプリ内通知は別のジョブなので届いている
        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('メールサーバーに接続できません', $failed->exception);
        $this->assertSame(1, $user->notifications()->count());

        $this->restoreMailServer();
        Artisan::call('queue:retry', ['id' => [$failed->uuid]]);
        $this->runWorker();

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(1, $this->sentMails());
        $this->assertSame(1, $user->notifications()->count(), '再投入でアプリ内通知は重複しない');
    }

    public function test_announcement_request_enqueues_constant_number_of_jobs(): void
    {
        $admin = User::factory()->admin()->create();
        $students = User::factory()->student()->inProgress()->count(5)->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'お知らせ',
            'body' => '本文',
            'target_type' => 'all_students',
        ])->assertRedirect()->assertSessionHas('success', 'お知らせを 5 名に配信しました。');

        // 受講生が 5 人でも、リクエストの中で積むのは展開用のジョブ 1 件だけ
        $this->assertStringContainsString('DispatchAnnouncementJob', DB::table('jobs')->sole()->payload);

        $this->runWorker();

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(5, $this->sentMails());
        foreach ($students as $student) {
            $this->assertSame('admin_announcement', $student->notifications()->sole()->data['notification_type']);
        }
    }

    public function test_announcement_recipients_are_split_into_jobs_of_500(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $template = User::factory()->student()->inProgress()->make()->getAttributes();
        User::query()->insert(collect(range(1, 501))->map(fn (int $i) => [
            ...$template, 'id' => sprintf('01jzzzzzzzzzzzzzzzzzzz%04d', $i), 'email' => "bulk{$i}@example.test",
        ])->all());

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'お知らせ', 'body' => '本文', 'target_type' => 'all_students',
        ])->assertRedirect();

        $sizes = Queue::pushed(DispatchAnnouncementJob::class)->map(fn (DispatchAnnouncementJob $job) => count($job->recipientIds));
        $this->assertSame([500, 1], $sizes->all());
        $this->assertSame(501, Announcement::sole()->dispatched_count);
    }

    public function test_announcement_expansion_leaves_no_partial_jobs_when_it_fails_midway(): void
    {
        $students = User::factory()->student()->inProgress()->count(3)->create();
        $job = new DispatchAnnouncementJob(Announcement::factory()->create(), $students->pluck('id')->all());
        $inserted = 0;
        DB::beforeExecuting(function (string $query) use (&$inserted): void {
            // 3 人分 6 件のうち 4 件目で DB エラーを起こす
            if (str_starts_with($query, 'insert into `jobs`') && ++$inserted === 4) {
                DB::select('select * from table_that_does_not_exist');
            }
        });

        try {
            app()->call([$job, 'handle']);
            $this->fail('DB エラーが握りつぶされています');
        } catch (QueryException) {
        }
        $this->assertDatabaseCount('jobs', 0);

        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('jobs', 6);
    }

    public function test_one_broken_address_does_not_stop_other_recipients(): void
    {
        $broken = User::factory()->student()->inProgress()->create(['email' => 'not-an-email']);
        $ok = User::factory()->student()->inProgress()->create();

        DispatchAnnouncementJob::dispatch(Announcement::factory()->create(), [$broken->id, $ok->id]);
        $this->runWorker();

        $this->assertSame($ok->email, $this->sentMails()->sole()->getEnvelope()->getRecipients()[0]->getAddress());
        // 失敗したメールだけが再試行待ちに残る
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(1, $broken->notifications()->count());
    }

    public function test_user_who_left_while_waiting_does_not_receive(): void
    {
        $withdrawn = User::factory()->student()->inProgress()->create();
        $graduated = User::factory()->student()->inProgress()->create();
        app(NotificationDispatcher::class)->send(
            [$withdrawn, $graduated],
            new AdminAnnouncementNotification(Announcement::factory()->create()),
        );
        $withdrawn->delete();
        $graduated->update(['status' => 'graduated']);

        $this->runWorker();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertCount(0, $this->sentMails());
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_reminder_is_recorded_immediately_so_next_run_does_not_enqueue_again(): void
    {
        $meeting = $this->tomorrowMeeting();
        $action = app(SendMeetingReminderAction::class);

        $this->assertTrue($action($meeting, MeetingReminderWindow::Eve, now()));
        // worker が処理する前に次の起動が来ても、配信済みの記録があるので積まない
        $this->assertFalse($action($meeting, MeetingReminderWindow::Eve, now()));

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('jobs', 2);

        $this->runWorker();

        $this->assertCount(2, $this->sentMails());
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_reminder_mail_is_skipped_when_meeting_is_canceled_or_out_of_date(): void
    {
        $meeting = $this->tomorrowMeeting();
        app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve, now());
        $meeting->update(['status' => MeetingStatus::Canceled->value]);
        $this->runWorker();

        $another = $this->tomorrowMeeting();
        app(SendMeetingReminderAction::class)($another, MeetingReminderWindow::Eve, now());
        $this->travelTo(Carbon::parse('2026-12-21 00:00:00'));
        $this->runWorker();

        $this->assertCount(0, $this->sentMails());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /**
     * メールのジョブと配信済みの記録は、どちらの登録に失敗しても片方だけ残らない。
     */
    #[TestWith(['jobs'])]
    #[TestWith(['notifications'])]
    public function test_reminder_record_and_mail_job_are_committed_together(string $failingTable): void
    {
        $meeting = $this->tomorrowMeeting();
        $fail = true;
        DB::beforeExecuting(function (string $query) use (&$fail, $failingTable): void {
            if ($fail && str_starts_with($query, "insert into `{$failingTable}`")) {
                DB::select('select * from table_that_does_not_exist');
            }
        });

        try {
            app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve, now());
            $this->fail('DB エラーが握りつぶされています');
        } catch (QueryException) {
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);

        $fail = false;
        $this->assertTrue(app(SendMeetingReminderAction::class)($meeting, MeetingReminderWindow::Eve, now()));
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_invitation_mail_is_queued(): void
    {
        $admin = User::factory()->admin()->create();

        $invitation = app(IssueInvitationAction::class)('coach@example.test', UserRole::Coach, null, $admin);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(0, $this->sentMails());

        $this->runWorker();

        $this->assertInstanceOf(Invitation::class, $invitation);
        $this->assertSame('coach@example.test', $this->sentMails()->sole()->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertSame([30, 120, 600], (new InvitationMail($invitation))->backoff());
    }

    public function test_password_reset_mail_is_queued_without_exposing_token(): void
    {
        $user = User::factory()->student()->inProgress()->create();

        $user->sendPasswordResetNotification('plain-reset-token');

        $payload = DB::table('jobs')->sole()->payload;
        $this->assertStringContainsString(class_basename(ResetPasswordNotification::class), $payload);
        $this->assertStringNotContainsString('plain-reset-token', $payload, 'トークンの平文が jobs テーブルに残っています');

        $this->runWorker();

        $this->assertStringContainsString('plain-reset-token', $this->sentMails()->sole()->toString());
    }

    /**
     * worker は default キューだけを処理する。別名のキューに積むと、担当コーチの変更がチャットの参加者に反映されない。
     */
    public function test_coach_assignment_listener_uses_the_queue_worker_processes(): void
    {
        Event::fakeExcept([CertificationCoachAttached::class]);
        $coach = User::factory()->coach()->inProgress()->create();

        app(AttachAction::class)(Certification::factory()->published()->create(), $coach, User::factory()->admin()->create());

        $job = DB::table('jobs')->sole();
        $this->assertSame('default', $job->queue);
        $this->assertStringContainsString(class_basename(SyncChatMembersOnCoachAssignmentChanged::class), $job->payload);
    }

    public function test_job_timeout_is_shorter_than_retry_after(): void
    {
        $retryAfter = config('queue.connections.database.retry_after');

        foreach ([new ResetPasswordNotification('token'), new DispatchAnnouncementJob(new Announcement, [])] as $job) {
            $this->assertLessThan($retryAfter, $job->timeout, '処理中のジョブを別の worker が二重に実行するおそれがあります');
        }
    }
}
