<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\AiChat\AiChatLlmClient;
use App\Services\AiChat\FakeAiChatClient;
use App\Services\AiChat\GeminiAiChatClient;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarSyncService;
use App\Services\Stripe\FakeStripeGateway;
use App\Services\Stripe\StripeApiGateway;
use App\Services\Stripe\StripeGateway;
use App\Services\Stripe\StripeWebhookVerifier;
use App\View\Composers\EnrollmentSwitcherComposer;
use App\View\Composers\NotificationBadgeComposer;
use App\View\Composers\SectionPageMetaComposer;
use App\View\Composers\SidebarBadgeComposer;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Google カレンダー連携(S-A-01): driver で実 API / fake を切り替える。
        // fake はテストで状態を書き換えられるよう、1 リクエスト(1 テスト)の中では同じインスタンスを使う。
        $this->app->scoped(GoogleCalendarClient::class, function () {
            $config = config('services.google_calendar');

            if (($config['driver'] ?? 'google') === 'fake') {
                return new FakeGoogleCalendarClient(dailyBusy: (string) ($config['fake_busy'] ?? ''));
            }

            return new GoogleApiCalendarClient(
                clientId: (string) $config['client_id'],
                clientSecret: (string) $config['client_secret'],
                redirectUri: (string) $config['redirect_uri'],
                timeout: (float) $config['timeout'],
            );
        });

        // 空き状況のメモ化を 1 リクエストの中だけで効かせる
        $this->app->scoped(GoogleCalendarSyncService::class);

        // AI 相談(S-A-02): driver で Gemini / fake を切り替える。fake はテストで状態を書き換えられるよう scoped
        $this->app->scoped(AiChatLlmClient::class, function () {
            $config = config('ai-chat');

            if (($config['driver'] ?? 'gemini') === 'fake') {
                return new FakeAiChatClient;
            }

            return new GeminiAiChatClient(
                apiKey: $config['gemini']['api_key'] ?? null,
                model: (string) ($config['gemini']['model'] ?? 'gemini-2.5-flash-lite'),
                baseUrl: (string) ($config['gemini']['base_url'] ?? 'https://generativelanguage.googleapis.com/v1beta'),
                timeout: (float) ($config['gemini']['timeout'] ?? 60),
            );
        });

        // 追加面談購入(S-A-03): driver で Stripe / fake を切り替える。fake はテストで状態を書き換えられるよう scoped
        $this->app->scoped(StripeGateway::class, function () {
            $config = config('services.stripe');

            if (($config['driver'] ?? 'stripe') === 'fake') {
                return new FakeStripeGateway;
            }

            return new StripeApiGateway(secretKey: $config['secret'] ?? null);
        });

        // Webhook の署名検証は driver によらず常に行う(fake でも署名シークレットが必要)
        $this->app->bind(StripeWebhookVerifier::class, fn () => new StripeWebhookVerifier(
            secret: config('services.stripe.webhook_secret'),
            tolerance: (int) config('services.stripe.webhook_tolerance', 300),
        ));
    }

    public function boot(): void
    {
        View::composer('layouts._partials.sidebar-*', SidebarBadgeComposer::class);
        View::composer('layouts._partials.topbar', NotificationBadgeComposer::class);
        View::composer('components.enrollment-switcher', EnrollmentSwitcherComposer::class);
        View::composer('learning.sections.show', SectionPageMetaComposer::class);
    }
}
