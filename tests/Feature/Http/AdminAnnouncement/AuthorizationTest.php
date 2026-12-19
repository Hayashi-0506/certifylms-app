<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AdminAnnouncement;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 管理者お知らせの 4 エンドポイントが管理者専用で、受講生 / コーチ / 未ログインを拒否すること、
 * 配信の不可逆性として編集 / 更新 / 削除のルートが存在しないことを検証する。
 */
class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_and_coach_are_forbidden_on_every_endpoint(): void
    {
        Notification::fake();
        $announcement = Announcement::factory()->create();
        User::factory()->student()->inProgress()->create();

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user)->get(route('admin.announcements.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.announcements.create'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.announcements.show', $announcement))->assertForbidden();
            $this->actingAs($user)
                ->post(route('admin.announcements.store'), [
                    'title' => '不正な配信',
                    'body' => '本文',
                    'target_type' => 'all_students',
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('announcements', 1);
        Notification::assertNothingSent();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $announcement = Announcement::factory()->create();

        $this->get(route('admin.announcements.index'))->assertRedirect(route('login'));
        $this->get(route('admin.announcements.show', $announcement))->assertRedirect(route('login'));
        $this->post(route('admin.announcements.store'))->assertRedirect(route('login'));
    }

    public function test_edit_update_and_destroy_routes_do_not_exist(): void
    {
        $this->assertFalse(Route::has('admin.announcements.edit'));
        $this->assertFalse(Route::has('admin.announcements.update'));
        $this->assertFalse(Route::has('admin.announcements.destroy'));

        $announcement = Announcement::factory()->create(['title' => '元のタイトル']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch('/admin/announcements/'.$announcement->id, ['title' => '改ざん'])
            ->assertStatus(405);
        $this->actingAs($admin)
            ->delete('/admin/announcements/'.$announcement->id)
            ->assertStatus(405);

        $this->assertSame('元のタイトル', $announcement->refresh()->title);
    }
}
