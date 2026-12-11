<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\User;
use App\Policies\NotificationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * NotificationPolicy: 本人宛の通知のみ閲覧・既読化できることを検証する。
 */
class NotificationPolicyTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_only_owner_can_view_and_update(): void
    {
        $policy = new NotificationPolicy;
        $owner = User::factory()->student()->create();
        $notification = $this->makeNotification($owner);

        $this->assertTrue($policy->view($owner, $notification));
        $this->assertTrue($policy->update($owner, $notification));

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create(), User::factory()->admin()->create()] as $other) {
            $this->assertFalse($policy->view($other, $notification));
            $this->assertFalse($policy->update($other, $notification));
        }
    }
}
