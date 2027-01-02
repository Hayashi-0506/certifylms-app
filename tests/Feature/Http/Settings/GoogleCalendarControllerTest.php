<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Models\GoogleCalendarCredential;
use App\Models\User;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarControllerTest extends TestCase
{
    use RefreshDatabase;

    private const MEETING_TAB = '/settings/profile?tab=meeting';

    private FakeGoogleCalendarClient $google;

    protected function setUp(): void
    {
        parent::setUp();

        $this->google = new FakeGoogleCalendarClient(calendarId: 'coach.taro@gmail.example');
        $this->app->instance(GoogleCalendarClient::class, $this->google);
    }

    /**
     * 連携を始めて、Google の同意画面へ渡された state(JSON)を返す。
     */
    private function startConnect(User $coach, ?string $redirectPath = self::MEETING_TAB): string
    {
        $response = $this->actingAs($coach)
            ->get(route('settings.google-calendar.redirect', array_filter(['redirect_path' => $redirectPath])))
            ->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['state'];
    }

    public function test_connect_passes_coach_id_and_redirect_path_as_json_state(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $state = json_decode($this->startConnect($coach), true);

        $this->assertSame($coach->id, $state['coach_id']);
        $this->assertSame('/settings/profile?tab=meeting', $state['redirect_path']);
        $this->assertNull(session('google_calendar_oauth'));
    }

    public function test_callback_with_valid_state_saves_credential(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);

        $response = $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]));

        $response->assertRedirect(self::MEETING_TAB);
        $response->assertSessionHas('success', 'Google カレンダーと連携しました。');
        $credential = $coach->fresh()->googleCredential;
        $this->assertNotNull($credential);
        $this->assertSame('coach.taro@gmail.example', $credential->calendar_id);
        $this->assertNotEmpty($credential->access_token);
        $this->assertNotEmpty($credential->refresh_token);
        $this->assertTrue($credential->token_expires_at->isFuture());
        $this->assertNotNull($credential->connected_at);
    }

    public function test_callback_does_not_depend_on_session(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);
        $this->flushSession();

        $this->actingAs($coach)->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]))->assertRedirect(self::MEETING_TAB);

        $this->assertNotNull($coach->fresh()->googleCredential);
    }

    public function test_meeting_tab_shows_result_after_connect(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($coach)
            ->followingRedirects()
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => self::MEETING_TAB]))
            ->assertOk()
            ->assertViewIs('settings.profile')
            ->assertSee('Google カレンダーと連携しました。')
            ->assertSee('連携中')
            ->assertSee('coach.taro@gmail.example')
            ->assertSee('面談可能時間枠');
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

    /**
     * @return array<string, array{0: Closure(string, string): (string|null)}>
     */
    public static function invalidStates(): array
    {
        $edit = fn (string $state, array $changes) => json_encode([...json_decode($state, true), ...$changes]);

        return [
            'state なし' => [fn () => null],
            'JSON ではない' => [fn () => 'forged-state'],
            'JSON の配列ではない' => [fn () => '"text"'],
            '署名のない JSON' => [fn (string $state, string $coachId) => json_encode(['coach_id' => $coachId, 'redirect_path' => '/dashboard'])],
            '署名が違う' => [fn (string $state) => $edit($state, ['signature' => str_repeat('0', 64)])],
            '戻り先を書き換えた' => [fn (string $state) => $edit($state, ['redirect_path' => 'https://evil.example.com'])],
            '項目が文字列ではない' => [fn (string $state) => $edit($state, ['coach_id' => ['x']])],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_callback_rejects_invalid_state_with_400(Closure $forge): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $forge($this->startConnect($coach), $coach->id);

        $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]))
            ->assertStatus(400)
            ->assertSee('Google カレンダー連携のリクエストを確認できませんでした。');

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_rejects_state_started_by_another_coach(): void
    {
        // 攻撃者が自分で始めた連携の callback URL を、別のコーチに踏ませるケース
        $attacker = User::factory()->coach()->inProgress()->create();
        $victim = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($attacker);
        $forged = json_encode([...json_decode($state, true), 'coach_id' => $victim->id]);

        foreach ([$state, $forged] as $attack) {
            $this->actingAs($victim)
                ->get(route('settings.google-calendar.callback', [
                    'code' => FakeGoogleCalendarClient::VALID_CODE,
                    'state' => $attack,
                ]))
                ->assertStatus(400);
        }

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_returns_400_when_refresh_token_is_missing(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);
        $this->google->withoutRefreshToken = true;

        $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]))->assertStatus(400);

        $this->assertDatabaseCount('google_calendar_credentials', 0);
    }

    public function test_callback_when_user_denied_consent(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach);

        $response = $this->get(route('settings.google-calendar.callback', [
            'error' => 'access_denied',
            'state' => $state,
        ]));

        $response->assertRedirect(self::MEETING_TAB);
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

        $response->assertRedirect(self::MEETING_TAB);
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

        $response->assertRedirect(self::MEETING_TAB);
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
            'タブ文字' => ["/\t/evil.example.com"],
            '長すぎるパス' => ['/'.str_repeat('a', 255)],
        ];
    }

    #[DataProvider('externalRedirectPaths')]
    public function test_connect_replaces_invalid_redirect_path_with_meeting_tab(string $path): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $state = json_decode($this->startConnect($coach, $path), true);

        $this->assertSame(self::MEETING_TAB, $state['redirect_path']);
    }

    public function test_connect_defaults_redirect_path_to_meeting_tab(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $state = json_decode($this->startConnect($coach, null), true);

        $this->assertSame(self::MEETING_TAB, $state['redirect_path']);
    }

    public function test_callback_returns_to_given_internal_path(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $state = $this->startConnect($coach, '/settings/availability');

        $this->get(route('settings.google-calendar.callback', [
            'code' => FakeGoogleCalendarClient::VALID_CODE,
            'state' => $state,
        ]))->assertRedirect('/settings/availability');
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

    #[DataProvider('nonCoachRoles')]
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
