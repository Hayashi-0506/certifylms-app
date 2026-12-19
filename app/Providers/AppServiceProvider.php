<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleApiCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarSyncService;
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
    }

    public function boot(): void
    {
        View::composer('layouts._partials.sidebar-*', SidebarBadgeComposer::class);
        View::composer('layouts._partials.topbar', NotificationBadgeComposer::class);
        View::composer('components.enrollment-switcher', EnrollmentSwitcherComposer::class);
        View::composer('learning.sections.show', SectionPageMetaComposer::class);
    }
}
