<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Avatar;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function userStateProvider(): array
    {
        return [
            '受講生(受講中)' => ['student'],
            '受講生(修了済)' => ['graduated'],
            'コーチ' => ['coach'],
            '管理者' => ['admin'],
        ];
    }

    #[DataProvider('userStateProvider')]
    public function test_each_role_can_upload_avatar(string $state): void
    {
        $user = match ($state) {
            'student' => User::factory()->student()->inProgress()->create(),
            'graduated' => User::factory()->student()->graduated()->create(),
            'coach' => User::factory()->coach()->create(),
            'admin' => User::factory()->admin()->create(),
        };

        $response = $this->actingAs($user)->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('me.png', 200, 200),
        ]);

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertSessionHas('success', 'アイコン画像を更新しました。');

        $path = $user->fresh()->getRawOriginal('avatar_url');
        $this->assertMatchesRegularExpression('#^avatars/[0-9A-Z]{26}\.png$#', $path);
        Storage::disk('public')->assertExists($path);
    }

    #[DataProvider('allowedTypeProvider')]
    public function test_allowed_image_types_are_accepted(string $filename, string $mimeType): void
    {
        $user = User::factory()->student()->create();

        $this->actingAs($user)->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->create($filename, 10, $mimeType),
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($user->fresh()->getRawOriginal('avatar_url'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function allowedTypeProvider(): array
    {
        return [
            'PNG' => ['a.png', 'image/png'],
            'JPG' => ['a.jpg', 'image/jpeg'],
            'JPEG' => ['a.jpeg', 'image/jpeg'],
            'WebP' => ['a.webp', 'image/webp'],
        ];
    }

    public function test_replacing_avatar_deletes_previous_uploaded_file(): void
    {
        $user = User::factory()->student()->create();
        Storage::disk('public')->put('avatars/old.png', 'old');
        $user->forceFill(['avatar_url' => 'avatars/old.png'])->save();

        $this->actingAs($user)->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('new.png'),
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        Storage::disk('public')->assertMissing('avatars/old.png');
        Storage::disk('public')->assertExists($user->fresh()->getRawOriginal('avatar_url'));
    }

    public function test_missing_file_is_rejected(): void
    {
        $user = User::factory()->student()->create();

        $response = $this->actingAs($user)
            ->from(route('settings.profile.edit', ['tab' => 'profile']))
            ->post(route('settings.avatar.store'), []);

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertSessionHasErrors(['avatar' => 'アイコン画像 を入力してください。']);
    }

    public function test_file_larger_than_2mb_is_rejected(): void
    {
        $user = User::factory()->student()->create();

        $response = $this->actingAs($user)
            ->from(route('settings.profile.edit', ['tab' => 'profile']))
            ->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->create('big.png', 2049, 'image/png'),
            ]);

        $response->assertSessionHasErrors(['avatar' => 'アイコン画像 は 2048 KB 以下のファイルを指定してください。']);
        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
    }

    #[DataProvider('disallowedTypeProvider')]
    public function test_disallowed_file_types_are_rejected(string $filename, string $mimeType): void
    {
        $user = User::factory()->student()->create();

        $response = $this->actingAs($user)
            ->from(route('settings.profile.edit', ['tab' => 'profile']))
            ->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->create($filename, 10, $mimeType),
            ]);

        $response->assertSessionHasErrors(['avatar' => 'アイコン画像 は次のファイル形式を指定してください: png, jpg, jpeg, webp']);
        $this->assertNull($user->fresh()->getRawOriginal('avatar_url'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function disallowedTypeProvider(): array
    {
        return [
            'GIF' => ['anim.gif', 'image/gif'],
            'SVG' => ['icon.svg', 'image/svg+xml'],
            'PDF' => ['doc.pdf', 'application/pdf'],
        ];
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('me.png'),
        ])->assertRedirect('/login');
    }
}
