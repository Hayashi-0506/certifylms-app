<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Avatar;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_user_can_delete_own_avatar_and_file_is_removed(): void
    {
        $user = User::factory()->coach()->create();
        Storage::disk('public')->put('avatars/mine.png', 'img');
        $user->forceFill(['avatar_url' => 'avatars/mine.png'])->save();

        $response = $this->actingAs($user)->delete(route('settings.avatar.destroy'));

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertSessionHas('success', 'アイコン画像を削除しました。');
        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
        Storage::disk('public')->assertMissing('avatars/mine.png');
    }

    public function test_graduated_student_can_delete_avatar(): void
    {
        $user = User::factory()->student()->graduated()->create(['avatar_url' => 'avatars/grad.png']);
        Storage::disk('public')->put('avatars/grad.png', 'img');

        $this->actingAs($user)->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
    }

    public function test_initials_are_shown_after_deletion(): void
    {
        $user = User::factory()->student()->create(['name' => '山田 花子', 'avatar_url' => 'avatars/x.png']);
        Storage::disk('public')->put('avatars/x.png', 'img');

        $this->actingAs($user)->delete(route('settings.avatar.destroy'));

        $response = $this->actingAs($user->fresh())->get(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertOk();
        $response->assertDontSee('avatars/x.png');
        $response->assertDontSee('画像を削除する');
    }

    public function test_deleting_when_no_avatar_is_a_no_op(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => null]);

        $this->actingAs($user)->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
    }

    public function test_other_users_avatar_is_not_affected(): void
    {
        $me = User::factory()->student()->create(['avatar_url' => 'avatars/me.png']);
        $other = User::factory()->student()->create(['avatar_url' => 'avatars/other.png']);
        Storage::disk('public')->put('avatars/me.png', 'img');
        Storage::disk('public')->put('avatars/other.png', 'img');

        $this->actingAs($me)->delete(route('settings.avatar.destroy'));

        $this->assertSame('avatars/other.png', $other->fresh()->getRawOriginal('avatar_url'));
        Storage::disk('public')->assertExists('avatars/other.png');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->delete(route('settings.avatar.destroy'))->assertRedirect('/login');
    }
}
