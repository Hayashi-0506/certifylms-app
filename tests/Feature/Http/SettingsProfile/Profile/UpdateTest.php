<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Profile;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    public function test_each_role_can_update_own_name_and_bio(string $state): void
    {
        $user = $this->makeUser($state, ['meeting_url' => 'https://meet.google.com/old-room']);

        $response = $this->actingAs($user)->patch(route('settings.profile.update'), [
            'name' => '新しい 氏名',
            'bio' => '新しい自己紹介',
            'meeting_url' => 'https://meet.google.com/old-room',
        ]);

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertSessionHas('success', 'プロフィールを更新しました。');
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => '新しい 氏名',
            'bio' => '新しい自己紹介',
        ]);
    }

    public function test_bio_can_be_cleared(): void
    {
        $user = User::factory()->student()->create(['bio' => '消す予定']);

        $this->actingAs($user)->patch(route('settings.profile.update'), [
            'name' => $user->name,
            'bio' => '',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertNull($user->fresh()->bio);
    }

    public function test_email_role_and_status_are_not_changed_even_if_submitted(): void
    {
        $user = User::factory()->student()->create(['email' => 'before@example.com']);

        $this->actingAs($user)->patch(route('settings.profile.update'), [
            'name' => '氏名',
            'email' => 'after@example.com',
            'role' => UserRole::Admin->value,
            'status' => 'graduated',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $fresh = $user->fresh();
        $this->assertSame('before@example.com', $fresh->email);
        $this->assertSame(UserRole::Student, $fresh->role);
        $this->assertSame($user->status, $fresh->status);
    }

    public function test_coach_can_update_meeting_url(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/old-room']);

        $this->actingAs($coach)->patch(route('settings.profile.update'), [
            'name' => $coach->name,
            'meeting_url' => 'https://zoom.us/j/1234567890',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertSame('https://zoom.us/j/1234567890', $coach->fresh()->meeting_url);
    }

    public function test_coach_can_clear_meeting_url(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/old-room']);

        $response = $this->actingAs($coach)->patch(route('settings.profile.update'), [
            'name' => $coach->name,
            'meeting_url' => '',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $this->assertNull($coach->fresh()->meeting_url);
    }

    #[DataProvider('nonCoachProvider')]
    public function test_non_coach_cannot_set_meeting_url(string $state): void
    {
        $user = $this->makeUser($state);

        $this->actingAs($user)->patch(route('settings.profile.update'), [
            'name' => '氏名',
            'meeting_url' => 'https://meet.google.com/should-be-ignored',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertNull($user->fresh()->meeting_url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonCoachProvider(): array
    {
        return [
            '受講生' => ['student'],
            '管理者' => ['admin'],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            '氏名が空' => [['name' => ''], 'name', '氏名 を入力してください。'],
            '氏名が 51 文字' => [['name' => str_repeat('あ', 51)], 'name', '氏名 は 50 文字以内で入力してください。'],
            '自己紹介が 1001 文字' => [['name' => '氏名', 'bio' => str_repeat('あ', 1001)], 'bio', '自己紹介 は 1000 文字以内で入力してください。'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidInputProvider')]
    public function test_validation_errors_are_shown(array $input, string $field, string $message): void
    {
        $user = User::factory()->student()->create(['name' => '元の氏名']);

        $response = $this->actingAs($user)
            ->from(route('settings.profile.edit', ['tab' => 'profile']))
            ->patch(route('settings.profile.update'), $input);

        $response->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));
        $response->assertSessionHasErrors([$field => $message]);
        $this->assertSame('元の氏名', $user->fresh()->name);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidMeetingUrlProvider(): array
    {
        return [
            'URL 形式でない' => ['not-a-url', '固定面談 URL の形式が正しくありません。'],
            '501 文字' => ['https://example.com/'.str_repeat('a', 481), '固定面談 URL は 500 文字以内で入力してください。'],
        ];
    }

    #[DataProvider('invalidMeetingUrlProvider')]
    public function test_coach_meeting_url_validation(string $url, string $message): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/old-room']);

        $response = $this->actingAs($coach)
            ->from(route('settings.profile.edit', ['tab' => 'profile']))
            ->patch(route('settings.profile.update'), [
                'name' => $coach->name,
                'meeting_url' => $url,
            ]);

        $response->assertSessionHasErrors(['meeting_url' => $message]);
        $this->assertSame('https://meet.google.com/old-room', $coach->fresh()->meeting_url);
    }

    public function test_only_logged_in_user_is_updated(): void
    {
        $me = User::factory()->student()->create(['name' => '自分']);
        $other = User::factory()->student()->create(['name' => '他人']);

        $this->actingAs($me)->patch(route('settings.profile.update'), [
            'id' => $other->id,
            'user_id' => $other->id,
            'name' => '書き換え',
        ]);

        $this->assertSame('書き換え', $me->fresh()->name);
        $this->assertSame('他人', $other->fresh()->name);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->patch(route('settings.profile.update'), ['name' => 'x'])->assertRedirect('/login');
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function makeUser(string $state, array $attributes = []): User
    {
        $factory = match ($state) {
            'student' => User::factory()->student()->inProgress(),
            'graduated' => User::factory()->student()->graduated(),
            'coach' => User::factory()->coach(),
            'admin' => User::factory()->admin(),
        };

        return $factory->create($attributes);
    }
}
