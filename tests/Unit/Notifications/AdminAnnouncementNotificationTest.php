<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Models\Announcement;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AdminAnnouncementNotification の data(一覧・詳細ページが参照する値)とメール内容を検証する。
 */
class AdminAnnouncementNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payload_contains_full_body_and_links_to_notification_detail(): void
    {
        $recipient = User::factory()->student()->create(['name' => '受講 花子']);
        $announcement = Announcement::factory()->create([
            'title' => '年末年始の運営休止について',
            'body' => "12/29〜1/3 は運営を休止します。\n\n".str_repeat('詳細', 60),
        ]);

        $notification = new AdminAnnouncementNotification($announcement);
        $notification->id = '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d';
        $data = $notification->toArray($recipient);

        $this->assertSame(['database', 'mail'], $notification->via($recipient));
        $this->assertSame('admin_announcement', $data['notification_type']);
        $this->assertSame('年末年始の運営休止について', $data['title']);
        $this->assertStringStartsWith('12/29〜1/3 は運営を休止します。 詳細', $data['message']);
        $this->assertStringEndsWith('…', $data['message']);
        $this->assertSame($announcement->body, $data['body']);
        $this->assertSame($announcement->id, $data['announcement_id']);
        $this->assertSame('/notifications/9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', $data['url']);

        $mail = $notification->toMail($recipient);
        $this->assertSame('【Certify LMS】年末年始の運営休止について', $mail->subject);
        $this->assertStringContainsString('受講 花子', $mail->greeting);
        $this->assertContains('12/29〜1/3 は運営を休止します。', $mail->introLines);
        $this->assertContains(str_repeat('詳細', 60), $mail->introLines);
        $this->assertNotContains('', $mail->introLines);
        $this->assertSame(url($data['url']), $mail->actionUrl);
    }
}
