<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 面談パック管理の全 10 エンドポイントが管理者専用で、受講生 / コーチ / 未ログインを拒否することを検証する。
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
            ['get', 'admin.meeting-packs.index', false],
            ['get', 'admin.meeting-packs.create', false],
            ['post', 'admin.meeting-packs.store', false],
            ['get', 'admin.meeting-packs.show', true],
            ['get', 'admin.meeting-packs.edit', true],
            ['patch', 'admin.meeting-packs.update', true],
            ['delete', 'admin.meeting-packs.destroy', true],
            ['post', 'admin.meeting-packs.publish', true],
            ['post', 'admin.meeting-packs.archive', true],
            ['post', 'admin.meeting-packs.unarchive', true],
        ];
    }

    public function test_student_and_coach_are_forbidden_on_every_endpoint(): void
    {
        $plan = MeetingPack::factory()->draft()->create(['name' => '元の名前']);

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            foreach ($this->endpoints() as [$method, $route, $needsPlan]) {
                $url = $needsPlan ? route($route, $plan) : route($route);

                $this->actingAs($user)
                    ->{$method}($url, ['name' => '改ざん', 'meeting_count' => 1, 'price' => 0])
                    ->assertForbidden();
            }
        }

        $plan->refresh();
        $this->assertSame('元の名前', $plan->name);
        $this->assertSame('draft', $plan->status->value);
        $this->assertDatabaseCount('meeting_packs', 1);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $plan = MeetingPack::factory()->create();

        $this->get(route('admin.meeting-packs.index'))->assertRedirect(route('login'));
        $this->get(route('admin.meeting-packs.show', $plan))->assertRedirect(route('login'));
    }
}
