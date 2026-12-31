<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * 外部通信をしない GoogleCalendarClient 実装(GOOGLE_CALENDAR_DRIVER=fake)。
 *
 * Google の OAuth クライアントを用意しなくても、ローカルで連携 → 空き枠の除外 → 予定の登録・削除 → 解除を
 * 一通り確認できるようにするためのもの。テストでは各プロパティを書き換えて Google 側の状態や障害を再現する。
 *
 * - 同意画面: Google へは行かず、そのまま callback に認可コード「fake-code」を付けて戻る
 * - 空き状況: $busy を指定していなければ、毎日 $dailyBusy(既定は config の fake_busy)の時間帯を予定ありとみなす
 * - 予定: 登録・削除した内容を $events に記録する
 */
final class FakeGoogleCalendarClient implements GoogleCalendarClient
{
    public const VALID_CODE = 'fake-code';

    /** 例外を投げさせる(Google 障害の再現) */
    public bool $failing = false;

    /** 認可コードの引き換えで refresh_token を返さない */
    public bool $withoutRefreshToken = false;

    /** @var array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>|null user_id ごとの予定。null なら を使う */
    public ?array $busy = null;

    /** @var list<string> 毎日予定ありとみなす時間帯(HH:MM-HH:MM) */
    public array $dailyBusy;

    /** @var array<string, GoogleCalendarEvent> 登録されている予定(イベント ID => 内容) */
    public array $events = [];

    /** @var list<string> 削除されたイベント ID */
    public array $deletedEventIds = [];

    /** @var list<string> 許可を取り消した refresh_token */
    public array $revokedTokens = [];

    /** busyIntervals の呼び出し回数(同一リクエスト内のキャッシュ確認用) */
    public int $busyCalls = 0;

    public function __construct(
        public string $calendarId = 'google-calendar-demo@example.com',
        ?string $dailyBusy = null,
    ) {
        $this->dailyBusy = array_values(array_filter(array_map('trim', explode(',', (string) $dailyBusy))));
    }

    public function authorizationUrl(string $state): string
    {
        return route('settings.google-calendar.callback', ['code' => self::VALID_CODE, 'state' => $state]);
    }

    public function exchangeCode(string $code): GoogleCalendarToken
    {
        $this->throwIfFailing();
        if ($code !== self::VALID_CODE) {
            throw new GoogleCalendarException('認可コードが不正です。');
        }
        if ($this->withoutRefreshToken) {
            throw GoogleOAuthException::missingRefreshToken();
        }

        return new GoogleCalendarToken(
            calendarId: $this->calendarId,
            accessToken: 'fake-access-'.Str::random(20),
            refreshToken: 'fake-refresh-'.Str::random(20),
            expiresAt: CarbonImmutable::now()->addHour(),
        );
    }

    public function busyIntervals(GoogleCalendarCredential $credential, CarbonInterface $from, CarbonInterface $to): array
    {
        $this->busyCalls++;
        $this->throwIfFailing();

        if ($this->busy !== null) {
            return array_values(array_filter(
                $this->busy[$credential->user_id] ?? [],
                fn (array $i) => $i['start']->lessThan($to) && $i['end']->greaterThan($from),
            ));
        }

        $intervals = [];
        for ($day = CarbonImmutable::parse($from)->startOfDay(); $day->lessThan($to); $day = $day->addDay()) {
            foreach ($this->dailyBusy as $range) {
                [$start, $end] = array_map('trim', explode('-', $range));
                $intervals[] = [
                    'start' => CarbonImmutable::parse($day->format('Y-m-d').' '.$start),
                    'end' => CarbonImmutable::parse($day->format('Y-m-d').' '.$end),
                ];
            }
        }

        return $intervals;
    }

    public function insertEvent(GoogleCalendarCredential $credential, GoogleCalendarEvent $event): string
    {
        $this->throwIfFailing();
        $eventId = 'fake-event-'.Str::lower(Str::random(16));
        $this->events[$eventId] = $event;

        return $eventId;
    }

    public function deleteEvent(GoogleCalendarCredential $credential, string $eventId): void
    {
        $this->throwIfFailing();
        unset($this->events[$eventId]);
        $this->deletedEventIds[] = $eventId;
    }

    public function revoke(GoogleCalendarCredential $credential): void
    {
        $this->throwIfFailing();
        $this->revokedTokens[] = $credential->refresh_token;
    }

    private function throwIfFailing(): void
    {
        if ($this->failing) {
            throw new GoogleCalendarException('Google カレンダーとの通信に失敗しました(fake)。');
        }
    }
}
