<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Avatar;

use App\Models\User;
use App\UseCases\Avatar\DestroyAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DestroyActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_clears_avatar_and_deletes_uploaded_file(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => 'avatars/me.png']);
        Storage::disk('public')->put('avatars/me.png', 'img');

        (new DestroyAction)($user);

        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
        Storage::disk('public')->assertMissing('avatars/me.png');
    }

    public function test_external_url_avatar_is_cleared_without_deleting_files(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => 'https://example.com/me.png']);
        Storage::disk('public')->put('avatars/someone-else.png', 'img');

        (new DestroyAction)($user);

        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
        Storage::disk('public')->assertExists('avatars/someone-else.png');
    }

    public function test_no_avatar_is_a_no_op(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => null]);
        $updatedAt = $user->updated_at;

        (new DestroyAction)($user);

        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
        $this->assertEquals($updatedAt, $user->fresh()->updated_at);
    }
}
