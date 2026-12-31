<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Api\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * `POST /api/v1/notifications/{notification}/read`(ポップオーバーの行クリック)と
 * `POST /api/v1/notifications/read-all`(全件既読)を検証する。
 */
class MarkAsReadTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_marks_own_notification_as_read_and_returns_destination(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['url' => '/chat/01JABC']);
        $this->makeNotification($student);

        $this->actingAs($student)
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertOk()
            ->assertJsonPath('data.id', $notification->id)
            ->assertJsonPath('data.is_unread', false)
            ->assertJsonPath('meta.redirect_url', '/chat/01JABC')
            ->assertJsonPath('meta.unread_count', 1);

        $this->assertNotNull($notification->refresh()->read_at);
    }

    public function test_already_read_notification_keeps_first_read_at(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, read: true);
        $notification->forceFill(['read_at' => now()->subDay()])->save();
        $firstReadAt = $notification->refresh()->read_at->toDateTimeString();

        $this->actingAs($student)
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 0);

        $this->assertSame($firstReadAt, $notification->refresh()->read_at->toDateTimeString());
    }

    public function test_unsafe_url_falls_back_to_notification_index(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['url' => 'https://evil.example.com/']);

        $this->actingAs($student)
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertJsonPath('meta.redirect_url', route('notifications.index'));
    }

    public function test_cannot_read_others_notification(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $other = User::factory()->coach()->inProgress()->create();
        $notification = $this->makeNotification($owner);

        $this->actingAs($other)
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertForbidden();

        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_unknown_notification_is_not_found(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->postJson(route('api.v1.notifications.read', strtolower((string) Str::ulid())))
            ->assertNotFound();
    }

    public function test_guest_and_admin_cannot_read_others_notification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student);

        $this->postJson(route('api.v1.notifications.read', $notification))->assertUnauthorized();
        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertForbidden();

        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_read_all_marks_only_own_unread(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $mine1 = $this->makeNotification($coach);
        $mine2 = $this->makeNotification($coach);
        $alreadyRead = $this->makeNotification($coach, read: true);
        $alreadyRead->forceFill(['read_at' => now()->subDay()])->save();
        $firstReadAt = $alreadyRead->refresh()->read_at->toDateTimeString();
        $others = $this->makeNotification($other);

        $this->actingAs($coach)
            ->postJson(route('api.v1.notifications.readAll'))
            ->assertOk()
            ->assertExactJson(['meta' => ['marked_count' => 2, 'unread_count' => 0]]);

        $this->assertNotNull($mine1->refresh()->read_at);
        $this->assertNotNull($mine2->refresh()->read_at);
        $this->assertSame($firstReadAt, $alreadyRead->refresh()->read_at->toDateTimeString());
        $this->assertNull($others->refresh()->read_at);
    }

    public function test_read_all_without_unread_returns_zero(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->postJson(route('api.v1.notifications.readAll'))
            ->assertOk()
            ->assertExactJson(['meta' => ['marked_count' => 0, 'unread_count' => 0]]);
    }

    public function test_read_all_requires_login_and_admin_has_nothing_to_read(): void
    {
        $this->postJson(route('api.v1.notifications.readAll'))->assertUnauthorized();
        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('api.v1.notifications.readAll'))
            ->assertOk()
            ->assertExactJson(['meta' => ['marked_count' => 0, 'unread_count' => 0]]);
    }
}
