<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 各通知の data(一覧画面が参照する notification_type / title / message / url)とメール内容を検証する。
 */
class AppNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_qa_reply_notification_payload(): void
    {
        $recipient = User::factory()->student()->create(['name' => '質問 花子']);
        $thread = QaThread::factory()->byUser($recipient)->create(['title' => '正規化の判断基準']);
        $reply = QaReply::factory()->forThread($thread)->byUser(User::factory()->coach()->create(['name' => 'コーチ 一郎']))->create(['body' => "推移的関数従属を\n確認しましょう"]);

        $notification = new QaReplyReceivedNotification($reply);
        $data = $notification->toArray($recipient);

        $this->assertSame(['database', 'mail'], $notification->via($recipient));
        $this->assertSame('qa_reply_received', $data['notification_type']);
        $this->assertSame('あなたの質問に回答がありました', $data['title']);
        $this->assertStringContainsString('コーチ 一郎', $data['message']);
        $this->assertStringContainsString('正規化の判断基準', $data['message']);
        $this->assertStringContainsString('推移的関数従属を 確認しましょう', $data['message']);
        $this->assertSame('/qa-board/'.$thread->id.'#reply-'.$reply->id, $data['url']);

        $mail = $notification->toMail($recipient);
        $this->assertSame('【Certify LMS】あなたの質問に回答がありました', $mail->subject);
        $this->assertSame(route('notifications.index'), $mail->actionUrl);
        $this->assertStringContainsString('質問 花子', $mail->greeting);
    }

    public function test_chat_message_notification_payload_truncates_long_body(): void
    {
        $message = ChatMessage::factory()->create(['body' => str_repeat('あ', 200)]);
        $data = (new ChatMessageReceivedNotification($message))->toArray(User::factory()->create());

        $this->assertSame('chat_message_received', $data['notification_type']);
        $this->assertStringEndsWith('さんから新着メッセージ', $data['title']);
        $this->assertLessThanOrEqual(80, mb_strwidth($data['message']));
        $this->assertSame('/chat-rooms/'.$message->chat_room_id, $data['url']);
    }

    public function test_meeting_notifications_payload(): void
    {
        $student = User::factory()->student()->create(['name' => '受講 太郎']);
        $coach = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $meeting = Meeting::factory()->reserved()->forStudent($student)->forCoach($coach)->create([
            'scheduled_at' => now()->setDate(2030, 1, 7)->setTime(10, 0),
            'topic' => '学習計画',
        ]);

        $reserved = (new MeetingReservedNotification($meeting))->toArray($coach);
        $this->assertSame('meeting_reserved', $reserved['notification_type']);
        $this->assertStringContainsString('受講 太郎', $reserved['message']);
        $this->assertStringContainsString('2030/01/07 10:00', $reserved['message']);
        $this->assertStringContainsString('学習計画', $reserved['message']);
        $this->assertSame('/meetings/'.$meeting->id, $reserved['url']);

        $canceled = (new MeetingCanceledNotification($meeting, $coach))->toArray($student);
        $this->assertSame('meeting_canceled', $canceled['notification_type']);
        $this->assertStringContainsString('コーチ 花子 さんが 2030/01/07 10:00 の面談をキャンセルしました', $canceled['message']);
        $this->assertSame(route('meetings.index', [], false), $canceled['url']);

        $canceledByStudent = (new MeetingCanceledNotification($meeting, $student))->toArray($coach);
        $this->assertSame(route('coach.meetings.index', [], false), $canceledByStudent['url']);
    }
}
