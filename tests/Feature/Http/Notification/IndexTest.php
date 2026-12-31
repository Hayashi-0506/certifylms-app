<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * `GET /notifications` の本人宛限定・新しい順・タブ(全件 / 未読のみ)・未読件数・ページネーションを検証する。
 */
class IndexTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_lists_only_own_notifications_newest_first(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student, ['title' => '古い通知'], createdAt: now()->subDay());
        $this->makeNotification($student, ['title' => '新しい通知']);
        $this->makeNotification($other, ['title' => '他人の通知']);

        $this->actingAs($student)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSeeInOrder(['新しい通知', '古い通知'])
            ->assertDontSee('他人の通知');
    }

    public function test_unread_tab_and_unread_count(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->makeNotification($coach, ['title' => '未読A']);
        $this->makeNotification($coach, ['title' => '未読B']);
        $this->makeNotification($coach, ['title' => '既読C'], read: true);

        $this->actingAs($coach)
            ->get(route('notifications.index'))
            ->assertSee('未読A')
            ->assertSee('既読C')
            ->assertViewHas('unreadCount', 2)
            ->assertSee('全件既読にする');

        $this->actingAs($coach)
            ->get(route('notifications.index', ['tab' => 'unread']))
            ->assertSee('未読A')
            ->assertDontSee('既読C')
            ->assertViewHas('tab', 'unread');
    }

    public function test_shows_empty_state_and_hides_mark_all_without_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('通知はありません')
            ->assertDontSee('全件既読にする');
    }

    public function test_paginates_by_20(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        for ($i = 0; $i < 21; $i++) {
            $this->makeNotification($student, createdAt: now()->subMinutes($i));
        }

        $this->assertCount(20, $this->actingAs($student)->get(route('notifications.index'))->viewData('notifications')->items());
        $this->assertCount(1, $this->actingAs($student)->get(route('notifications.index', ['page' => 2]))->viewData('notifications')->items());
    }

    public function test_invalid_tab_is_rejected(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->get(route('notifications.index', ['tab' => 'deleted']))
            ->assertSessionHasErrors('tab');
    }

    public function test_admin_can_open_and_sees_no_notifications(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $this->makeNotification(User::factory()->student()->inProgress()->create(), ['title' => '受講生の通知']);

        $this->actingAs($admin)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertViewHas('unreadCount', 0)
            ->assertSee('通知はありません')
            ->assertDontSee('受講生の通知');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
    }
}
