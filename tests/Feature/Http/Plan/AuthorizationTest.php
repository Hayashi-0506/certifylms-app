<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * プラン管理の全 10 エンドポイントが管理者専用で、受講生 / コーチ / 未ログインを拒否することを検証する。
 */
class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<array{0: string, 1: string, 2: bool}> [HTTP メソッド, ルート名, {plan} が必要か]
     */
    private function endpoints(): array
    {
        return [
            ['get', 'admin.plans.index', false],
            ['get', 'admin.plans.create', false],
            ['post', 'admin.plans.store', false],
            ['get', 'admin.plans.show', true],
            ['get', 'admin.plans.edit', true],
            ['put', 'admin.plans.update', true],
            ['delete', 'admin.plans.destroy', true],
            ['post', 'admin.plans.publish', true],
            ['post', 'admin.plans.archive', true],
            ['post', 'admin.plans.unarchive', true],
        ];
    }

    public function test_student_and_coach_are_forbidden_on_every_endpoint(): void
    {
        $plan = Plan::factory()->draft()->create(['name' => '元の名前']);

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            foreach ($this->endpoints() as [$method, $route, $needsPlan]) {
                $url = $needsPlan ? route($route, $plan) : route($route);

                $this->actingAs($user)
                    ->{$method}($url, ['name' => '改ざん', 'duration_days' => 1, 'default_meeting_quota' => 0])
                    ->assertForbidden();
            }
        }

        $plan->refresh();
        $this->assertSame('元の名前', $plan->name);
        $this->assertSame('draft', $plan->status->value);
        $this->assertDatabaseCount('plans', 1);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $plan = Plan::factory()->create();

        $this->get(route('admin.plans.index'))->assertRedirect(route('login'));
        $this->get(route('admin.plans.show', $plan))->assertRedirect(route('login'));
    }
}
