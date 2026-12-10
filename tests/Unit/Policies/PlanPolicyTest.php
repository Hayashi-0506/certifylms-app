<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Plan;
use App\Models\User;
use App\Policies\PlanPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PlanPolicy: 全 ability が管理者のみ、delete は「下書き かつ 未参照」のみ許可されることを検証する。
 */
class PlanPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_is_allowed(): void
    {
        $policy = new PlanPolicy;
        $plan = Plan::factory()->draft()->create();
        $admin = User::factory()->admin()->create();
        $others = [User::factory()->student()->create(), User::factory()->coach()->create()];

        $this->assertTrue($policy->viewAny($admin));
        $this->assertTrue($policy->create($admin));

        foreach (['view', 'update', 'delete', 'publish', 'archive', 'unarchive'] as $ability) {
            $this->assertTrue($policy->{$ability}($admin, $plan), $ability);
        }

        foreach ($others as $user) {
            $this->assertFalse($policy->viewAny($user));
            $this->assertFalse($policy->create($user));

            foreach (['view', 'update', 'delete', 'publish', 'archive', 'unarchive'] as $ability) {
                $this->assertFalse($policy->{$ability}($user, $plan), $ability);
            }
        }
    }

    public function test_delete_requires_unreferenced_draft(): void
    {
        $policy = new PlanPolicy;
        $admin = User::factory()->admin()->create();
        $referenced = Plan::factory()->draft()->create();
        User::factory()->student()->inProgress()->withPlan($referenced)->create();

        $this->assertTrue($policy->delete($admin, Plan::factory()->draft()->create()));
        $this->assertFalse($policy->delete($admin, Plan::factory()->published()->create()));
        $this->assertFalse($policy->delete($admin, Plan::factory()->archived()->create()));
        $this->assertFalse($policy->delete($admin, $referenced));
    }
}
