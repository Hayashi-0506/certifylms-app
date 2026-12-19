<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Models\GoogleCalendarCredential;
use App\Models\User;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleCalendarControllerTest extends TestCase
{
    use RefreshDatabase;

    private FakeGoogleCalendarClient $google;

    protected function setUp(): void
    {
        parent::setUp();

        $this->google = new FakeGoogleCalendarClient(calendarId: 'coach.taro@gmail.example');
        $this->app->instance(GoogleCalendarClient::class, $this->google);
    }

    /**
     * 連携を始めて、セッションに保存された state を返す。
     */
    private function startConnect(User $coach, string $redirectPath = '/settings/availability'): string
    {
        $this->actingAs($coach)
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => $redirectPath]))
            ->assertRedirect();

        return session('google_calendar_oauth.state');
    }

    public function test_connect_redirects_to_consent_screen_with_state(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $response = $this->actingAs($coach)
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => '/settings/availability']));

        $state = session('google_calendar_oauth.state');
        $this->assertIsString($state);
        $this->assertSame(40, strlen($state));
        $this->assertSame($coach->id, session('google_calendar_oauth.user_id'));
        $response->assertRedirect($this->google->authorizationUrl($state));
    }

    public function test_callback_with_valid_state_saves_credential(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);

        $response = $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('success', 'Google カレンダーと連携しました。');
        $credential = $coach->fresh()->googleCredential;
        $this->assertNotNull($credential);
        $this->assertSame('coach.taro@gmail.example', $credential->calendar_id);
        $this->assertNotEmpty($credential->access_token);
        $this->assertNotEmpty($credential->refresh_token);
        $this->assertTrue($credential->token_expires_at->isFuture());
        $this->assertNotNull($credential->connected_at);
        $this->assertNull(session('google_calendar_oauth'));
    }

    public function test_settings_page_shows_connection_state(): void
    {
        $connected = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($connected)->create(['calendar_id' => 'connected@gmail.example']);
        $notConnected = User::factory()->coach()->inProgress()->create();

        $this->actingAs($connected)->get(route('settings.availability.index'))
            ->assertOk()
            ->assertSee('連携中')
            ->assertSee('connected@gmail.example')
            ->assertSee('連携を解除する');

        $this->actingAs($notConnected)->get(route('settings.availability.index'))
            ->assertOk()
            ->assertSee('未連携')
            ->assertSee('Googleカレンダーと連携する');
    }

    public function test_callback_rejects_mismatched_state(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->startConnect($coach);

        $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => 'forged-state',
        ]))->assertForbidden();

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_rejects_request_without_started_connect(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($coach)->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => 'anything',
        ]))->assertForbidden();

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_rejects_state_started_by_another_coach(): void
    {
        // 攻撃者が自分で始めた連携の callback URL を、別のコーチに踏ませるケース
        $attacker = User::factory()->coach()->inProgress()->create();
        $victim = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($attacker);
        $pending = session('google_calendar_oauth');

        $this->actingAs($victim)
            ->withSession(['google_calendar_oauth' => $pending])
            ->get(route('settings.google-calendar.callback', [
                'code' => FakeGoogleCalendarClient::VALID_CODE,
                'state' => $state,
            ]))
            ->assertForbidden();

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_state_can_be_used_only_once(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);
        $params = ['code' => FakeGoogleCalendarClient::VALID_CODE, 'state' => $state];

        $this->get(route('settings.google-calendar.callback', $params))->assertRedirect();
        $this->get(route('settings.google-calendar.callback', $params))->assertForbidden();
    }

    public function test_callback_when_user_denied_consent(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);

        $response = $this->get(route('settings.google-calendar.callback', [
            'error' => 'access_denied',
            'state' => $state,
        ]));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('error', 'Google カレンダーとの連携をキャンセルしました。');
        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_when_google_rejects_code(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);

        $response = $this->get(route('settings.google-calendar.callback', [
            'code' => 'invalid-code',
            'state' => $state,
        ]));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_when_google_is_down(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);
        $this->google->failing = true;

        $response = $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_reconnect_overwrites_existing_credential(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($coach)->create(['calendar_id' => 'old@gmail.example']);
        $state = $this->startConnect($coach);

        $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]))->assertRedirect();

        $this->assertDatabaseCount('google_calendar_credentials', 1);
        $this->assertSame('coach.taro@gmail.example', $coach->fresh()->googleCredential->calendar_id);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function externalRedirectPaths(): array
    {
        return [
            'プロトコル相対 URL' => ['//evil.example.com/phish'],
            'バックスラッシュ' => ['/\\evil.example.com'],
            '絶対 URL' => ['https://evil.example.com'],
        ];
    }

    /**
     * @dataProvider externalRedirectPaths
     */
    public function test_connect_rejects_external_redirect_path(string $path): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($coach)
            ->from('/settings/availability')
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => $path]))
            ->assertSessionHasErrors('redirect_path');

        $this->assertNull(session('google_calendar_oauth'));
    }

    public function test_connect_defaults_redirect_path_to_settings(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($coach)->get(route('settings.google-calendar.redirect'))->assertRedirect();

        $this->assertSame('/settings/availability', session('google_calendar_oauth.redirect_path'));
    }

    public function test_destroy_disconnects_and_revokes(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $credential = GoogleCalendarCredential::factory()->forCoach($coach)->create();

        $response = $this->actingAs($coach)->delete(route('settings.google-calendar.destroy'));

        $response->assertRedirect(route('settings.availability.index'));
        $response->assertSessionHas('success', 'Google カレンダーとの連携を解除しました。');
        $this->assertDatabaseCount('google_calendar_credentials', 0);
        $this->assertSame([$credential->refresh_token], $this->google->revokedTokens);
    }

    public function test_destroy_succeeds_even_if_google_revoke_fails(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($coach)->create();
        $this->google->failing = true;

        $this->actingAs($coach)->delete(route('settings.google-calendar.destroy'))
            ->assertRedirect(route('settings.availability.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_destroy_only_affects_own_credential(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $other = User::factory()->coach()->inProgress()->create();
        GoogleCalendarCredential::factory()->forCoach($other)->create();

        $this->actingAs($coach)->delete(route('settings.google-calendar.destroy'))->assertRedirect();

        $this->assertNotNull($other->fresh()->googleCredential);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonCoachRoles(): array
    {
        return [
            '受講生' => ['student'],
            '管理者' => ['admin'],
        ];
    }

    /**
     * @dataProvider nonCoachRoles
     */
    public function test_non_coach_cannot_use_google_calendar_routes(string $role): void
    {
        $user = User::factory()->{$role}()->inProgress()->create();

        $this->actingAs($user)->get(route('settings.google-calendar.redirect'))->assertForbidden();
        $this->actingAs($user)->get(route('settings.google-calendar.callback', ['code' => 'x', 'state' => 'y']))->assertForbidden();
        $this->actingAs($user)->delete(route('settings.google-calendar.destroy'))->assertForbidden();

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('settings.google-calendar.redirect'))->assertRedirect('/login');
    }
}
