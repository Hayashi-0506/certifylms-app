<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * `GET /notifications/{notification}`(通知詳細ページ)を検証する。本人宛の通知のみ閲覧でき、開くと既読になる。
 */
class ShowTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_recipient_can_read_full_body_and_notification_is_marked_as_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, [
            'notification_type' => 'admin_announcement',
            'title' => '年末年始の運営休止について',
            'message' => '12/29〜1/3 は…',
            'body' => "12/29〜1/3 は運営を休止します。\n<b>太字</b>",
        ]);

        $this->actingAs($student)
            ->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('年末年始の運営休止について')
            ->assertSee('運営からのお知らせ')
            ->assertSee('12/29〜1/3 は運営を休止します。')
            ->assertSee('&lt;b&gt;太字&lt;/b&gt;', false);

        $this->assertNotNull($notification->refresh()->read_at);
    }

    public function test_already_read_notification_keeps_first_read_at(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, read: true);
        $notification->forceFill(['read_at' => now()->subDay()])->save();
        $firstReadAt = $notification->refresh()->read_at->toDateTimeString();

        $this->actingAs($student)->get(route('notifications.show', $notification))->assertOk();

        $this->assertSame($firstReadAt, $notification->refresh()->read_at->toDateTimeString());
    }

    public function test_other_users_notification_is_forbidden(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($owner);

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get(route('notifications.show', $notification))->assertForbidden();
        }

        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_unknown_notification_returns_404(): void
    {
        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->get(route('notifications.show', '00000000-0000-0000-0000-000000000000'))
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $notification = $this->makeNotification(User::factory()->student()->inProgress()->create());

        $this->get(route('notifications.show', $notification))->assertRedirect(route('login'));
    }
}
