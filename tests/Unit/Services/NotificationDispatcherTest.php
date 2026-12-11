<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\QaReply;
use App\Models\User;
use App\Notifications\QaReplyReceivedNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * NotificationDispatcher の配信対象制御(ロール / 利用状態 / 本人除外 / 重複除外)と送信失敗時の継続を検証する。
 */
class NotificationDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_in_progress_students_and_coaches_receive(): void
    {
        Notification::fake();
        $dispatcher = app(NotificationDispatcher::class);
        $notification = new QaReplyReceivedNotification(QaReply::factory()->create());

        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();
        $invited = User::factory()->student()->invited()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $withdrawn = User::factory()->student()->withdrawn()->create();
        $withdrawn->delete();

        $dispatcher->send([$student, $coach, $admin, $invited, $graduated, $withdrawn, null], $notification);

        Notification::assertSentTo([$student, $coach], QaReplyReceivedNotification::class);
        foreach ([$admin, $invited, $graduated, $withdrawn] as $user) {
            Notification::assertNotSentTo($user, QaReplyReceivedNotification::class);
        }
    }

    public function test_actor_is_excluded_and_duplicates_are_sent_once(): void
    {
        Notification::fake();
        $dispatcher = app(NotificationDispatcher::class);
        $notification = new QaReplyReceivedNotification(QaReply::factory()->create());
        $actor = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();

        $dispatcher->send([$actor, $student, $student], $notification, actor: $actor);

        Notification::assertNotSentTo($actor, QaReplyReceivedNotification::class);
        Notification::assertSentToTimes($student, QaReplyReceivedNotification::class, 1);
    }

    public function test_failure_for_one_recipient_is_reported_and_others_still_receive(): void
    {
        $dispatcher = app(NotificationDispatcher::class);
        $notification = new QaReplyReceivedNotification(QaReply::factory()->create());
        $broken = User::factory()->student()->inProgress()->create(['email' => 'not-an-email']);
        $ok = User::factory()->student()->inProgress()->create();
        $reported = [];
        $this->app->make(ExceptionHandler::class)
            ->reportable(function (\Throwable $e) use (&$reported) {
                $reported[] = $e;

                return false;
            });

        $dispatcher->send([$broken, $ok], $notification);

        $this->assertNotEmpty($reported, '不正なメールアドレスへの送信失敗が report されていません');
        $this->assertSame(1, $ok->notifications()->count());
    }
}
