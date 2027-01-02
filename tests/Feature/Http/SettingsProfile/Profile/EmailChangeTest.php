<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * メールアドレスの変更は管理者経由のため、本人が Fortify 既定のエンドポイントから変更できないことを検証する。
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_change_own_email_through_fortify_endpoint(): void
    {
        $user = User::factory()->student()->inProgress()->create(['email' => 'before@example.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => '変更後', 'email' => 'after@example.com'])
            ->assertNotFound();

        $this->assertSame('before@example.com', $user->refresh()->email);
    }
}
