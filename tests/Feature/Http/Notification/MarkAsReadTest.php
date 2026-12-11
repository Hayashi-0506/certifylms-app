<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * `POST /notifications/{notification}/read`(行クリック)と `POST /notifications/read-all` を検証する。
 */
class MarkAsReadTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_click_marks_as_read_and_redirects_to_related_screen(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['url' => '/qa-board/01JABCDEFGHJKMNPQRSTVWXYZ0#reply-1']);

        $this->actingAs($student)
            ->post(route('notifications.markAsRead', $notification))
            ->assertRedirect('/qa-board/01JABCDEFGHJKMNPQRSTVWXYZ0#reply-1');

        $this->assertNotNull($notification->refresh()->read_at);
    }

    public function test_already_read_notification_keeps_first_read_at(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, read: true);
        $notification->forceFill(['read_at' => now()->subDay()])->save();
        $firstReadAt = $notification->refresh()->read_at->toDateTimeString();

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))->assertRedirect();

        $this->assertSame($firstReadAt, $notification->refresh()->read_at->toDateTimeString());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unsafeUrls(): array
    {
        return [
            '外部 URL' => ['https://evil.example.com/'],
            'スキーム相対 URL' => ['//evil.example.com/'],
            'url なし' => [null],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_falls_back_to_index_for_unsafe_or_missing_url(mixed $url): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['url' => $url]);

        $this->actingAs($student)
            ->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.index'));
    }

    public function test_cannot_read_others_notification(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $other = User::factory()->coach()->inProgress()->create();
        $notification = $this->makeNotification($owner);

        $this->actingAs($other)->post(route('notifications.markAsRead', $notification))->assertForbidden();

        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_unknown_notification_is_not_found(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->post(route('notifications.markAsRead', ['notification' => '00000000-0000-0000-0000-000000000000']))
            ->assertNotFound();
    }

    public function test_mark_all_as_read_affects_only_own_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student);
        $this->makeNotification($student);
        $othersNotification = $this->makeNotification($other);

        $this->actingAs($student)
            ->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('success', '2 件の通知を既読にしました。');

        $this->assertSame(0, $student->unreadNotifications()->count());
        $this->assertNull($othersNotification->refresh()->read_at);
    }

    public function test_guest_cannot_mark(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student);

        $this->post(route('notifications.markAsRead', $notification))->assertRedirect(route('login'));
        $this->post(route('notifications.markAllAsRead'))->assertRedirect(route('login'));

        $this->assertNull($notification->refresh()->read_at);
    }
}
