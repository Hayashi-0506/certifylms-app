<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Api\Notification;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * 通知 JSON API の Sanctum SPA Cookie 認証(CSRF)を検証する。
 *
 * テスト実行中は VerifyCsrfToken が素通しになるため、本テストだけ素通しを止めた VerifyCsrfToken に差し替える。
 * stateful ドメイン(localhost)からのリクエストは、セッションの CSRF トークンと一致しない更新系リクエストを 419 で拒否する。
 */
class CookieAuthTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app->make(Encrypter::class)) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_csrf_cookie_endpoint_issues_xsrf_token_cookie(): void
    {
        $this->withHeader('Referer', 'http://localhost/')
            ->get('/sanctum/csrf-cookie')
            ->assertNoContent()
            ->assertCookie('XSRF-TOKEN');
    }

    public function test_update_without_csrf_token_is_rejected(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student);

        $this->actingAs($student)
            ->withSession(['_token' => 'session-token'])
            ->withHeader('Referer', 'http://localhost/')
            ->postJson(route('api.v1.notifications.read', $notification))
            ->assertStatus(419);

        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_update_with_matching_csrf_token_succeeds(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student);

        $this->actingAs($student)
            ->withSession(['_token' => 'session-token'])
            ->withHeaders(['Referer' => 'http://localhost/', 'X-CSRF-TOKEN' => 'session-token'])
            ->postJson(route('api.v1.notifications.readAll'))
            ->assertOk()
            ->assertJsonPath('meta.marked_count', 1);
    }

    public function test_get_does_not_require_csrf_token(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->withSession(['_token' => 'session-token'])
            ->withHeader('Referer', 'http://localhost/')
            ->getJson(route('api.v1.notifications.index'))
            ->assertOk();
    }
}
