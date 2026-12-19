<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Models\GoogleCalendarCredential;
use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarClient;

/**
 * Google の同意画面から戻ってきた認可コードをトークンに引き換え、コーチの連携情報として保存するユースケース。
 *
 * 1 コーチ 1 連携。すでに連携情報がある場合(別アカウントでの連携し直し等)は上書きする。
 * state の照合(本人が始めた連携か)は Controller で完了済みの前提。
 */
final class ConnectAction
{
    public function __construct(private readonly GoogleCalendarClient $client) {}

    /**
     * @throws GoogleCalendarException
     */
    public function __invoke(User $coach, string $code): GoogleCalendarCredential
    {
        $token = $this->client->exchangeCode($code);

        return GoogleCalendarCredential::query()->updateOrCreate(
            ['user_id' => $coach->id],
            [
                'calendar_id' => $token->calendarId,
                'access_token' => $token->accessToken,
                'refresh_token' => $token->refreshToken,
                'token_expires_at' => $token->expiresAt,
                'connected_at' => now(),
            ],
        );
    }
}
