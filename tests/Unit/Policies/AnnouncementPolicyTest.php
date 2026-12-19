<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Announcement;
use App\Models\User;
use App\Policies\AnnouncementPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AnnouncementPolicy: 閲覧・配信は管理者のみ許可し、編集 / 削除(取消・再配信)は管理者でも許可しないことを検証する。
 */
class AnnouncementPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_can_view_and_create(): void
    {
        $policy = new AnnouncementPolicy;
        $announcement = Announcement::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->assertTrue($policy->viewAny($admin));
        $this->assertTrue($policy->view($admin, $announcement));
        $this->assertTrue($policy->create($admin));

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->assertFalse($policy->viewAny($user));
            $this->assertFalse($policy->view($user, $announcement));
            $this->assertFalse($policy->create($user));
        }
    }

    public function test_nobody_can_update_or_delete_dispatched_announcement(): void
    {
        $announcement = Announcement::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->assertFalse($admin->can('update', $announcement));
        $this->assertFalse($admin->can('delete', $announcement));
    }
}
