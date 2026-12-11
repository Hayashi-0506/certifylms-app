<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Transport\ArrayTransport;
use Tests\TestCase;

/**
 * 業務イベント(質問への回答 / チャット送信 / 面談予約 / 面談キャンセル)で、当事者へ通知が発火することを検証する。
 */
class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function assignedCertification(User $coach): Certification
    {
        $certification = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $certification->id, 'user_id' => $coach->id]);

        return $certification;
    }

    public function test_qa_reply_notifies_thread_author_by_database_and_mail(): void
    {
        Notification::fake();
        $author = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $thread = QaThread::factory()->byUser($author)->forCertification($this->assignedCertification($coach))->create();

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $thread), ['body' => '過去問 3 年分で確認しましょう'])
            ->assertRedirect();

        Notification::assertSentTo(
            $author,
            QaReplyReceivedNotification::class,
            function (QaReplyReceivedNotification $notification, array $channels) use ($author, $thread) {
                $data = $notification->toArray($author);

                return $channels === ['database', 'mail']
                    && $data['notification_type'] === 'qa_reply_received'
                    && str_starts_with($data['url'], '/qa-board/'.$thread->id.'#reply-');
            },
        );
        Notification::assertNotSentTo($coach, QaReplyReceivedNotification::class);
    }

    public function test_self_reply_does_not_notify(): void
    {
        Notification::fake();
        $author = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($author)->create();

        $this->actingAs($author)->post(route('qa-board.replies.store', $thread), ['body' => '自己解決しました'])->assertRedirect();

        Notification::assertNothingSent();
    }

    public function test_graduated_author_does_not_receive(): void
    {
        Notification::fake();
        $author = User::factory()->student()->graduated()->create();
        $replier = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($author)->create();

        $this->actingAs($replier)->post(route('qa-board.replies.store', $thread), ['body' => '回答します'])->assertRedirect();

        Notification::assertNothingSent();
    }

    public function test_chat_message_notifies_other_members_only(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = $this->assignedCertification($coach);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach->id]);

        $this->actingAs($student)
            ->post(route('chat.storeMessage', $room), ['body' => '相談したいです'])
            ->assertRedirect(route('chat.show', $room));

        Notification::assertSentTo(
            $coach,
            ChatMessageReceivedNotification::class,
            fn (ChatMessageReceivedNotification $n) => $n->toArray($coach)['url'] === route('chat.show', $room, false),
        );
        Notification::assertNotSentTo($student, ChatMessageReceivedNotification::class);
    }

    public function test_meeting_reservation_notifies_assigned_coach(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/room']);
        $certification = $this->assignedCertification($coach);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        $this->actingAs($student)
            ->post(route('meetings.store', $enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '学習計画の相談',
            ])
            ->assertRedirect();

        Notification::assertSentTo($coach, MeetingReservedNotification::class);
        Notification::assertNotSentTo($student, MeetingReservedNotification::class);
    }

    public function test_meeting_cancel_notifies_counterpart(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $byStudent = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(3)->startOfHour()]);
        $byCoach = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(4)->startOfHour()]);

        $this->actingAs($student)->post(route('meetings.cancel', $byStudent))->assertRedirect();
        Notification::assertSentToTimes($coach, MeetingCanceledNotification::class, 1);
        Notification::assertNotSentTo($student, MeetingCanceledNotification::class);

        $this->actingAs($coach)->post(route('meetings.cancel', $byCoach))->assertRedirect();
        Notification::assertSentToTimes($student, MeetingCanceledNotification::class, 1);
        Notification::assertSentToTimes($coach, MeetingCanceledNotification::class, 1);
    }

    public function test_notification_is_stored_and_mailed_without_fake(): void
    {
        $author = User::factory()->student()->inProgress()->create(['email' => 'author@example.test']);
        $replier = User::factory()->student()->inProgress()->create(['name' => '回答 太郎']);
        $thread = QaThread::factory()->byUser($author)->create(['title' => 'サブネットの計算']);

        $this->actingAs($replier)->post(route('qa-board.replies.store', $thread), ['body' => '2 の 6 乗から 2 を引きます'])->assertRedirect();

        $stored = $author->notifications()->sole();
        $this->assertNull($stored->read_at);
        $this->assertSame('qa_reply_received', $stored->data['notification_type']);
        $this->assertStringContainsString('回答 太郎', $stored->data['message']);
        $this->assertStringContainsString('サブネットの計算', $stored->data['message']);

        /** @var ArrayTransport $transport */
        $transport = app('mailer')->getSymfonyTransport();
        $this->assertCount(1, $transport->messages());
        $this->assertSame('author@example.test', $transport->messages()->first()->getEnvelope()->getRecipients()[0]->getAddress());
    }
}
