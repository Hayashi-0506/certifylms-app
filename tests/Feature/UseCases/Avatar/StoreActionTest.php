<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Avatar;

use App\Models\User;
use App\UseCases\Avatar\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_stores_file_under_avatars_and_saves_relative_path(): void
    {
        $user = User::factory()->student()->create();

        (new StoreAction)($user, UploadedFile::fake()->image('me.jpg'));

        $path = $user->fresh()->getRawOriginal('avatar_url');
        $this->assertStringStartsWith('avatars/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_extension_is_decided_by_content_not_client_filename(): void
    {
        $user = User::factory()->student()->create();

        (new StoreAction)($user, UploadedFile::fake()->create('evil.php', 10, 'image/png'));

        $this->assertStringEndsWith('.png', $user->fresh()->getRawOriginal('avatar_url'));
    }

    public function test_previous_uploaded_file_is_deleted_on_replace(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => 'avatars/old.png']);
        Storage::disk('public')->put('avatars/old.png', 'old');

        (new StoreAction)($user, UploadedFile::fake()->image('new.png'));

        Storage::disk('public')->assertMissing('avatars/old.png');
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_external_url_avatar_is_replaced_without_touching_storage(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => 'https://example.com/me.png']);
        Storage::disk('public')->put('unrelated/keep.png', 'keep');

        (new StoreAction)($user, UploadedFile::fake()->image('new.png'));

        $this->assertStringStartsWith('avatars/', $user->fresh()->getRawOriginal('avatar_url'));
        Storage::disk('public')->assertExists('unrelated/keep.png');
    }
}
