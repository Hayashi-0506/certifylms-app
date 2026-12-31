<?php

declare(strict_types=1);

namespace Tests\Feature\View;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TopBar の通知ポップオーバーの出し分け(受講生・コーチには出し、管理者にはベルだけを出す)を検証する。
 */
class NotificationPopoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_and_coach_have_popover(): void
    {
        foreach (['student', 'coach'] as $role) {
            $user = User::factory()->{$role}()->inProgress()->create();

            $this->actingAs($user)
                ->get(route('notifications.index'))
                ->assertOk()
                ->assertSee('data-notification-popover-trigger', false)
                ->assertSee('aria-haspopup="dialog"', false)
                ->assertSee('data-notification-popover-panel', false);
        }
    }

    public function test_admin_has_bell_without_popover(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('data-notification-popover-trigger', false)
            ->assertDontSee('aria-controls="notification-popover-panel"', false)
            ->assertDontSee('data-notification-popover-panel', false);
    }
}
