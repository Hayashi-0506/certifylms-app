<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Api\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * `GET /api/v1/notifications`(通知ポップオーバーの一覧)を検証する。
 * 本人宛限定・新しい順・タブ・最新 20 件・未読件数・レスポンスの形・認証 / ロール。
 */
class IndexTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    public function test_returns_only_own_notifications_newest_first(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $old = $this->makeNotification($student, ['title' => '古い通知'], read: true, createdAt: now()->subHours(3));
        $new = $this->makeNotification($student, ['title' => '新しい通知', 'message' => '本文プレビュー', 'url' => '/qa-board/01JABC']);
        $this->makeNotification($other, ['title' => '他人の通知']);

        $this->actingAs($student)
            ->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.title', '新しい通知')
            ->assertJsonPath('data.0.message', '本文プレビュー')
            ->assertJsonPath('data.0.notification_type', 'qa_reply_received')
            ->assertJsonPath('data.0.url', '/qa-board/01JABC')
            ->assertJsonPath('data.0.is_unread', true)
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.links.read', route('api.v1.notifications.read', $new))
            ->assertJsonPath('data.1.id', $old->id)
            ->assertJsonPath('data.1.is_unread', false)
            ->assertJsonPath('data.1.created_at_human', '3時間前')
            ->assertJsonPath('meta.tab', 'all')
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonMissing(['title' => '他人の通知']);
    }

    public function test_unread_tab_returns_only_unread(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->makeNotification($coach, ['title' => '未読A']);
        $this->makeNotification($coach, ['title' => '既読B'], read: true);

        $this->actingAs($coach)
            ->getJson(route('api.v1.notifications.index', ['tab' => 'unread']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', '未読A')
            ->assertJsonPath('meta.tab', 'unread')
            ->assertJsonPath('meta.unread_count', 1);
    }

    public function test_returns_latest_20_with_has_more(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        for ($i = 0; $i < 21; $i++) {
            $this->makeNotification($student, ['title' => "通知{$i}"], createdAt: now()->subMinutes($i));
        }

        $this->actingAs($student)
            ->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.title', '通知0')
            ->assertJsonPath('meta.unread_count', 21)
            ->assertJsonPath('meta.has_more', true);
    }

    public function test_empty_list(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['tab' => 'all', 'unread_count' => 0, 'has_more' => false]]);
    }

    public function test_unsafe_url_is_replaced_with_notification_index(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student, ['url' => '//evil.example.com/']);

        $this->actingAs($student)
            ->getJson(route('api.v1.notifications.index'))
            ->assertJsonPath('data.0.url', route('notifications.index'));
    }

    public function test_invalid_tab_is_rejected(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->getJson(route('api.v1.notifications.index', ['tab' => 'archived']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tab' => '選択された タブ は無効です。']);
    }

    public function test_guest_gets_401_json(): void
    {
        $this->get(route('api.v1.notifications.index'))
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_admin_is_forbidden(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->getJson(route('api.v1.notifications.index'))
            ->assertForbidden();
    }
}
