<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleOAuthException;
use App\Models\GoogleCalendarCredential;
use Carbon\CarbonInterface;

/**
 * Google カレンダー(OAuth 2.0 + Calendar API)との通信を受け持つ境界。
 *
 * 実装は config('services.google_calendar.driver') で切り替える。
 * - google: GoogleApiCalendarClient(google/apiclient で実際の Google API を呼ぶ)
 * - fake: FakeGoogleCalendarClient(外部通信なし。ローカルでの動作確認とテスト用)
 *
 * 予定の操作はすべてコーチのプライマリカレンダーが対象。access_token の期限が切れていれば実装側で
 * refresh_token を使って更新し(新しいトークンは $credential に保存)、API を呼び直す。
 * 失敗はすべて GoogleCalendarException として投げる(フォールバックは呼び出し側の責務)。
 */
interface GoogleCalendarClient
{
    /**
     * Google の同意画面の URL。$state は CSRF 対策の照合値としてそのまま Google から callback に返ってくる。
     */
    public function authorizationUrl(string $state): string;

    /**
     * callback で受け取った認可コードをトークンに引き換える。ID トークンを検証し、連携したアカウントを特定する。
     *
     * @throws GoogleCalendarException
     * @throws GoogleOAuthException refresh_token が返されなかった(400)
     */
    public function exchangeCode(string $code): GoogleCalendarToken;

    /**
     * [$from, $to) の間で予定が入っている時間帯を返す。
     *
     * @return list<array{start: CarbonInterface, end: CarbonInterface}>
     *
     * @throws GoogleCalendarException
     */
    public function busyIntervals(GoogleCalendarCredential $credential, CarbonInterface $from, CarbonInterface $to): array;

    /**
     * 予定を登録し、Google 側のイベント ID を返す。
     *
     * @throws GoogleCalendarException
     */
    public function insertEvent(GoogleCalendarCredential $credential, GoogleCalendarEvent $event): string;

    /**
     * 予定を削除する。すでに削除されている(404 / 410)場合は成功として扱う。
     *
     * @throws GoogleCalendarException
     */
    public function deleteEvent(GoogleCalendarCredential $credential, string $eventId): void;

    /**
     * Google 側で LMS への許可を取り消す(連携解除時)。
     *
     * @throws GoogleCalendarException
     */
    public function revoke(GoogleCalendarCredential $credential): void;
}
