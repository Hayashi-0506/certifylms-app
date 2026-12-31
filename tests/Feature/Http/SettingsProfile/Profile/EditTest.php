<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile\Profile;

use App\Models\CoachAvailability;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditTest extends TestCase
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
    public function test_each_role_can_view_own_profile_settings(string $state): void
    {
        $user = $this->makeUser($state, ['name' => '設定 太郎', 'bio' => '自己紹介テキスト']);

        $response = $this->actingAs($user)->get(route('settings.profile.edit'));

        $response->assertOk();
        $response->assertViewIs('settings.profile');
        $response->assertViewHas('user', fn (User $viewUser) => $viewUser->is($user));
        $response->assertSee('設定 太郎');
        $response->assertSee($user->email);
        $response->assertSee('自己紹介テキスト');
    }

    public function test_coach_sees_meeting_url_field(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/abc-defg-hij']);

        $response = $this->actingAs($coach)->get(route('settings.profile.edit'));

        $response->assertOk();
        $response->assertSee('name="meeting_url"', false);
        $response->assertSee('https://meet.google.com/abc-defg-hij');
    }

    #[DataProvider('nonCoachProvider')]
    public function test_non_coach_does_not_see_meeting_url_field(string $state): void
    {
        $user = $this->makeUser($state);

        $response = $this->actingAs($user)->get(route('settings.profile.edit'));

        $response->assertOk();
        $response->assertDontSee('name="meeting_url"', false);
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

    public function test_password_tab_is_shown_with_tab_query(): void
    {
        $user = User::factory()->student()->create();

        $response = $this->actingAs($user)->get(route('settings.profile.edit', ['tab' => 'password']));

        $response->assertOk();
        $response->assertSee('name="current_password"', false);
        $response->assertDontSee('name="bio"', false);
    }

    public function test_coach_sees_meeting_tab(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->create(['start_time' => '13:00:00', 'end_time' => '15:00:00']);

        $response = $this->actingAs($coach)->get(route('settings.profile.edit', ['tab' => 'meeting']));

        $response->assertOk();
        $response->assertSee('Googleカレンダー連携');
        $response->assertSee('月曜日 13:00〜15:00 の時間枠を編集');
        $response->assertSee('availability-calendar');
        $response->assertDontSee('name="bio"', false);
    }

    #[DataProvider('nonCoachProvider')]
    public function test_non_coach_does_not_see_meeting_tab(string $state): void
    {
        $user = $this->makeUser($state);

        $response = $this->actingAs($user)->get(route('settings.profile.edit', ['tab' => 'meeting']));

        $response->assertOk();
        $response->assertDontSee('tab=meeting');
        $response->assertDontSee('Googleカレンダー連携');
        $response->assertSee('name="bio"', false);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('settings.profile.edit'))->assertRedirect('/login');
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
