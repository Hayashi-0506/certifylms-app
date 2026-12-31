<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarConnectFailedException;
use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleOAuthState;

/**
 * Google の同意画面から戻ってきたコーチの連携を完了するユースケース。戻り先のパスを返す。
 *
 * 1. state を検証する(LMS が発行した値で、coach_id がログイン中のコーチと一致するか)
 * 2. 認可コードをトークンに引き換え、連携情報として保存する
 *
 * 1 コーチ 1 連携。すでに連携情報がある場合(別アカウントでの連携し直し等)は上書きする。
 */
final class ConnectAction
{
    public function __construct(private readonly GoogleCalendarClient $client) {}

    /**
     * @param mixed $state callback のクエリ state(未検証)
     * @param mixed $code callback のクエリ code(未検証)。同意画面でキャンセルされた場合は付かない
     *
     * @throws GoogleOAuthException state 不一致・refresh_token なし(400)
     * @throws GoogleCalendarConnectFailedException キャンセル・認可コード不正・Google 障害
     */
    public function __invoke(User $coach, mixed $state, mixed $code): string
    {
        $verified = GoogleOAuthState::fromJson($state);
        if ($verified === null || $verified->coachId !== $coach->id) {
            throw GoogleOAuthException::stateMismatch();
        }

        if (! is_string($code) || $code === '') {
            throw GoogleCalendarConnectFailedException::cancelled($verified->redirectPath);
        }

        try {
            $token = $this->client->exchangeCode($code);
        } catch (GoogleCalendarException $e) {
            report($e);

            throw GoogleCalendarConnectFailedException::exchangeFailed($verified->redirectPath, $e);
        }

        GoogleCalendarCredential::query()->updateOrCreate(
            ['user_id' => $coach->id],
            [
                'calendar_id' => $token->calendarId,
                'access_token' => $token->accessToken,
                'refresh_token' => $token->refreshToken,
                'token_expires_at' => $token->expiresAt,
                'connected_at' => now(),
            ],
        );

        return $verified->redirectPath;
    }
}
