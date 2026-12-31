<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MeetingReminderNotification の data(通知一覧が参照する値)とメール内容を、受講生・コーチそれぞれの視点で検証する。
 */
class MeetingReminderNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Meeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->meeting = Meeting::factory()->reserved()
            ->forCoach(User::factory()->coach()->create(['name' => '指導 太郎']))
            ->forStudent(User::factory()->student()->create(['name' => '受講 花子']))
            ->create(['scheduled_at' => Carbon::parse('2026-12-21 10:00:00'), 'topic' => '過去問の進め方を相談したい']);
    }

    public function test_eve_payload_for_student_names_the_coach(): void
    {
        $student = $this->meeting->student;
        $notification = new MeetingReminderNotification($this->meeting, MeetingReminderWindow::Eve, $student);
        $data = $notification->toArray($student);

        $this->assertSame(['mail', 'database'], $notification->via($student));
        $this->assertSame('meeting_reminder', $data['notification_type']);
        $this->assertSame('明日、面談の予定があります', $data['title']);
        $this->assertSame('指導 太郎 コーチ との面談: 2026/12/21 10:00〜11:00 / 相談内容: 過去問の進め方を相談したい', $data['message']);
        $this->assertSame('/meetings/'.$this->meeting->id, $data['url']);
        $this->assertSame($this->meeting->id, $data['meeting_id']);
        $this->assertSame('eve', $data['window']);

        $mail = $notification->toMail($student);
        $this->assertSame('【Certify LMS】明日、面談の予定があります', $mail->subject);
        $this->assertStringContainsString('受講 花子', $mail->greeting);
        $this->assertContains($data['message'], $mail->introLines);
        $this->assertSame(url($data['url']), $mail->actionUrl);
    }

    public function test_one_hour_before_payload_for_coach_names_the_student(): void
    {
        $coach = $this->meeting->coach;
        $this->meeting->update(['topic' => '']);
        $notification = new MeetingReminderNotification($this->meeting, MeetingReminderWindow::OneHourBefore, $coach);
        $data = $notification->toArray($coach);

        $this->assertSame('まもなく面談が始まります(1 時間前)', $data['title']);
        $this->assertSame('受講 花子 さん との面談: 2026/12/21 10:00〜11:00', $data['message']);
        $this->assertSame('one_hour_before', $data['window']);

        $mail = $notification->toMail($coach);
        $this->assertSame('【Certify LMS】まもなく面談が始まります(1 時間前)', $mail->subject);
        $this->assertStringContainsString('指導 太郎', $mail->greeting);
    }
}
