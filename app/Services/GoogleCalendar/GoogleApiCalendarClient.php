<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Calendar\FreeBusyRequest;
use Google\Service\Calendar\FreeBusyRequestItem;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use Throwable;

/**
 * google/apiclient で実際の Google API を呼ぶ GoogleCalendarClient 実装。
 *
 * スコープは「予定の登録・削除(calendar.events)」「空き状況の参照(calendar.freebusy)」と、
 * 連携したアカウントを ID トークンで特定するための openid / email に絞る(予定の中身は読まない)。
 * refresh_token を確実に受け取るため access_type=offline + prompt=consent で同意画面を出す。
 *
 * access_token が切れていたら(保存済みの期限が近い / API が 401 を返した)refresh_token で更新し、API を 1 回だけ呼び直す。
 * 更新にも失敗したら GoogleCalendarException を投げ、呼び出し側(GoogleCalendarSyncService)がその API をスキップする。
 */
final class GoogleApiCalendarClient implements GoogleCalendarClient
{
    private const CALENDAR = 'primary';

    private const TIME_ZONE = 'Asia/Tokyo';

    /** 期限ちょうどの失効を避けるため、残りがこの秒数を切ったトークンは使う前に更新する */
    private const REFRESH_MARGIN_SECONDS = 60;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly float $timeout,
        // テストで Google への HTTP 通信を差し替えるための Guzzle ハンドラ(本番は null = 実通信)
        private readonly ?HandlerStack $handler = null,
    ) {}

    public function authorizationUrl(string $state): string
    {
        $client = $this->makeClient();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    public function exchangeCode(string $code): GoogleCalendarToken
    {
        $client = $this->makeClient();

        try {
            $token = $client->fetchAccessTokenWithAuthCode($code);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google の認可コードの引き換えに失敗しました。', 0, $e);
        }

        if (isset($token['error']) || empty($token['access_token'])) {
            throw new GoogleCalendarException('Google の認可コードの引き換えに失敗しました: '.($token['error'] ?? 'no access_token'));
        }
        // 同意画面でカレンダーの権限のチェックを外された場合は、連携しても予定の登録・空き状況の参照ができない
        $granted = explode(' ', (string) ($token['scope'] ?? ''));
        foreach ([Calendar::CALENDAR_EVENTS, Calendar::CALENDAR_FREEBUSY] as $required) {
            if (! in_array($required, $granted, true)) {
                throw new GoogleCalendarException('Google カレンダーの権限が許可されていません: '.$required);
            }
        }
        if (empty($token['refresh_token'])) {
            throw GoogleOAuthException::missingRefreshToken();
        }
        if (empty($token['id_token'])) {
            throw new GoogleCalendarException('Google から ID トークンが返されませんでした。');
        }

        // ID トークンの署名・発行者・宛先(aud = 自アプリの client_id)・有効期限を検証し、連携したアカウントを特定する
        try {
            $payload = $client->verifyIdToken($token['id_token']);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google の ID トークンを検証できませんでした。', 0, $e);
        }
        if (! is_array($payload) || empty($payload['email']) || ($payload['email_verified'] ?? false) !== true) {
            throw new GoogleCalendarException('Google の ID トークンが不正です。');
        }

        return new GoogleCalendarToken(
            calendarId: (string) $payload['email'],
            accessToken: (string) $token['access_token'],
            refreshToken: (string) $token['refresh_token'],
            expiresAt: CarbonImmutable::now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
        );
    }

    public function busyIntervals(GoogleCalendarCredential $credential, CarbonInterface $from, CarbonInterface $to): array
    {
        $request = new FreeBusyRequest;
        $request->setTimeMin($from->toRfc3339String());
        $request->setTimeMax($to->toRfc3339String());
        $request->setTimeZone(self::TIME_ZONE);
        $item = new FreeBusyRequestItem;
        $item->setId(self::CALENDAR);
        $request->setItems([$item]);

        try {
            $response = $this->callApi($credential, fn (Calendar $calendar) => $calendar->freebusy->query($request));
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google カレンダーの空き状況を取得できませんでした。', 0, $e);
        }

        $result = $response->getCalendars()[self::CALENDAR] ?? null;
        if ($result === null || ! empty($result->getErrors())) {
            throw new GoogleCalendarException('Google カレンダーの空き状況にエラーが含まれています。');
        }

        $intervals = [];
        foreach ($result->getBusy() as $period) {
            $intervals[] = [
                'start' => CarbonImmutable::parse($period->getStart())->setTimezone(config('app.timezone')),
                'end' => CarbonImmutable::parse($period->getEnd())->setTimezone(config('app.timezone')),
            ];
        }

        return $intervals;
    }

    public function insertEvent(GoogleCalendarCredential $credential, GoogleCalendarEvent $event): string
    {
        $body = new Event([
            'summary' => $event->summary,
            'description' => $event->description,
            'location' => $event->location,
        ]);
        $body->setStart(new EventDateTime(['dateTime' => $event->start->toRfc3339String(), 'timeZone' => self::TIME_ZONE]));
        $body->setEnd(new EventDateTime(['dateTime' => $event->end->toRfc3339String(), 'timeZone' => self::TIME_ZONE]));

        try {
            return (string) $this->callApi($credential, fn (Calendar $calendar) => $calendar->events->insert(self::CALENDAR, $body))->getId();
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google カレンダーへ予定を登録できませんでした。', 0, $e);
        }
    }

    public function deleteEvent(GoogleCalendarCredential $credential, string $eventId): void
    {
        try {
            $this->callApi($credential, fn (Calendar $calendar) => $calendar->events->delete(self::CALENDAR, $eventId));
        } catch (GoogleServiceException $e) {
            // コーチが Google 側で先に消していた場合は、目的(予定が残らない)を満たしているので成功扱い
            if (in_array($e->getCode(), [404, 410], true)) {
                return;
            }
            throw new GoogleCalendarException('Google カレンダーの予定を削除できませんでした。', 0, $e);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google カレンダーの予定を削除できませんでした。', 0, $e);
        }
    }

    public function revoke(GoogleCalendarCredential $credential): void
    {
        try {
            // refresh_token を取り消すと、同じ許可から発行された access_token も無効になる
            $revoked = $this->makeClient()->revokeToken($credential->refresh_token);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google 側で連携の許可を取り消せませんでした。', 0, $e);
        }

        if ($revoked !== true) {
            throw new GoogleCalendarException('Google 側で連携の許可を取り消せませんでした。');
        }
    }

    private function makeClient(): Client
    {
        $client = new Client;
        $client->setClientId($this->clientId);
        $client->setClientSecret($this->clientSecret);
        $client->setRedirectUri($this->redirectUri);
        $client->setScopes([
            'openid',
            'email',
            Calendar::CALENDAR_EVENTS,
            Calendar::CALENDAR_FREEBUSY,
        ]);
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setHttpClient(new GuzzleClient(array_filter([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->timeout,
            'handler' => $this->handler,
        ])));

        return $client;
    }

    /**
     * コーチのトークンで Calendar API を呼ぶ。トークンの期限切れなら refresh_token で更新してから 1 回だけ呼び直す。
     *
     * @template T
     *
     * @param Closure(Calendar): T $request
     *
     * @return T
     *
     * @throws GoogleCalendarException トークンを更新できなかった
     * @throws GoogleServiceException API がエラーを返した(更新後の再実行を含む)
     */
    private function callApi(GoogleCalendarCredential $credential, Closure $request): mixed
    {
        $refreshed = false;
        if ($credential->token_expires_at->lessThanOrEqualTo(now()->addSeconds(self::REFRESH_MARGIN_SECONDS))) {
            $this->refresh($credential);
            $refreshed = true;
        }

        try {
            return $request($this->calendarFor($credential));
        } catch (GoogleServiceException $e) {
            // 保存済みの期限より前に失効していた。更新した直後の 401 は、もう一度更新しても直らないので呼び直さない
            if ($e->getCode() !== 401 || $refreshed) {
                throw $e;
            }
        }

        $this->refresh($credential);

        return $request($this->calendarFor($credential));
    }

    private function calendarFor(GoogleCalendarCredential $credential): Calendar
    {
        $client = $this->makeClient();
        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'refresh_token' => $credential->refresh_token,
            'expires_in' => max(0, now()->diffInSeconds($credential->token_expires_at, false)),
            'created' => now()->getTimestamp(),
        ]);

        return new Calendar($client);
    }

    private function refresh(GoogleCalendarCredential $credential): void
    {
        try {
            $token = $this->makeClient()->fetchAccessTokenWithRefreshToken($credential->refresh_token);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google のアクセストークンを更新できませんでした。', 0, $e);
        }

        if (isset($token['error']) || empty($token['access_token'])) {
            // invalid_grant = コーチが Google 側で許可を取り消した等。再連携しない限り回復しない
            throw new GoogleCalendarException('Google のアクセストークンを更新できませんでした: '.($token['error'] ?? 'no access_token'));
        }

        $credential->forceFill([
            'access_token' => $token['access_token'],
            // Google が refresh_token を入れ替えた場合だけ新しい値で上書きする
            'refresh_token' => $token['refresh_token'] ?? $credential->refresh_token,
            'token_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
        ])->save();
    }
}
