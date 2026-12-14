<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Password;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use RefreshDatabase;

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
    public function test_each_role_can_change_password(string $state): void
    {
        $factory = match ($state) {
            'student' => User::factory()->student()->inProgress(),
            'graduated' => User::factory()->student()->graduated(),
            'coach' => User::factory()->coach(),
            'admin' => User::factory()->admin(),
        };
        $user = $factory->create(['password' => Hash::make('old-password')]);

        $response = $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'old-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'password']));
        $response->assertSessionHas('success', 'パスワードを変更しました。');
        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            '現在のパスワードが空' => [
                ['current_password' => '', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'],
                'current_password',
                '現在のパスワード を入力してください。',
            ],
            '現在のパスワードが違う' => [
                ['current_password' => 'wrong-password', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'],
                'current_password',
                '現在のパスワード が正しくありません。',
            ],
            '新しいパスワードが空' => [
                ['current_password' => 'old-password', 'password' => '', 'password_confirmation' => ''],
                'password',
                '新しいパスワード を入力してください。',
            ],
            '新しいパスワードが 7 文字' => [
                ['current_password' => 'old-password', 'password' => 'short12', 'password_confirmation' => 'short12'],
                'password',
                '新しいパスワード は 8 文字以上で入力してください。',
            ],
            '確認用が一致しない' => [
                ['current_password' => 'old-password', 'password' => 'new-password-123', 'password_confirmation' => 'different-123'],
                'password',
                '新しいパスワード と確認用の入力が一致しません。',
            ],
        ];
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('invalidInputProvider')]
    public function test_validation_errors_go_to_update_password_bag(array $input, string $field, string $message): void
    {
        $user = User::factory()->student()->create(['password' => Hash::make('old-password')]);
        $from = route('settings.profile.edit', ['tab' => 'password']);

        $response = $this->actingAs($user)->from($from)->put(route('settings.password.update'), $input);

        $response->assertRedirect($from);
        $response->assertSessionHasErrorsIn('updatePassword', [$field => $message]);
        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->put(route('settings.password.update'), [
            'current_password' => 'x',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect('/login');
    }
}
