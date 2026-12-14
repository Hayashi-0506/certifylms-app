<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * User のアイコン画像まわり(avatar_url アクセサ / storedAvatarPath)を検証する。
 */
class UserAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_avatar_url_is_null_when_not_set(): void
    {
        $user = User::factory()->create(['avatar_url' => null]);

        $this->assertNull($user->avatar_url);
        $this->assertNull($user->storedAvatarPath());
    }

    public function test_relative_path_is_converted_to_public_disk_url(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['avatar_url' => 'avatars/abc.png']);

        $this->assertSame(Storage::disk('public')->url('avatars/abc.png'), $user->avatar_url);
        $this->assertSame('avatars/abc.png', $user->storedAvatarPath());
    }

    public function test_external_url_is_returned_as_is_and_not_treated_as_stored_file(): void
    {
        $user = User::factory()->create(['avatar_url' => 'https://example.com/a.png']);

        $this->assertSame('https://example.com/a.png', $user->avatar_url);
        $this->assertNull($user->storedAvatarPath());
    }
}
