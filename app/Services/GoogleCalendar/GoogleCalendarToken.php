<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use Carbon\CarbonImmutable;

/**
 * OAuth 認可コードと引き換えに受け取ったトークンと、連携した Google アカウントのプライマリカレンダー ID。
 */
final class GoogleCalendarToken
{
    public function __construct(
        public readonly string $calendarId,
        public readonly string $accessToken,
        public readonly string $refreshToken,
        public readonly CarbonImmutable $expiresAt,
    ) {}
}
