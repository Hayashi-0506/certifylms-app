<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\MeetingPack;
use App\Models\User;
use App\Policies\MeetingPackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MeetingPackPolicy: 全 ability が管理者のみ許可されることを検証する。
 */
class MeetingPackPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_is_allowed_for_every_ability(): void
    {
        $policy = new MeetingPackPolicy;
        $plan = MeetingPack::factory()->create();
        $admin = User::factory()->admin()->create();
        $others = [User::factory()->student()->create(), User::factory()->coach()->create()];

        $this->assertTrue($policy->viewAny($admin));
        $this->assertTrue($policy->create($admin));

        foreach ($others as $user) {
            $this->assertFalse($policy->viewAny($user));
            $this->assertFalse($policy->create($user));
        }

        foreach (['view', 'update', 'delete', 'publish', 'archive', 'unarchive'] as $ability) {
            $this->assertTrue($policy->{$ability}($admin, $plan), $ability);

            foreach ($others as $user) {
                $this->assertFalse($policy->{$ability}($user, $plan), $ability);
            }
        }
    }
}
