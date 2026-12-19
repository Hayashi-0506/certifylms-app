<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Models\Meeting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * 面談機能から Google カレンダー連携を使うための窓口 Service。
 *
 * - 空き状況: 連携済みコーチの Google カレンダーで予定が入っている時間帯を返す(空き枠からの除外用)
 * - 予約成立: コーチの Google カレンダーへ面談の予定を登録し、イベント ID を面談に保存する
 * - キャンセル: 登録済みの予定を削除する
 *
 * Google との通信に失敗しても面談機能(空き枠の表示・予約・キャンセル)は止めない。
 * 失敗は report() でログに残し、空き状況は「予定なし」(= 連携していないコーチと同じ空き判定)、
 * 予定の登録・削除は「何もしない」として続ける。
 *
 * 空き状況は 1 リクエストの中で同じコーチ・同じ日を何度も聞かれる(枠の検証 → コーチの割当)ため、
 * 日単位でメモ化して Google への問い合わせを 1 回にする(AppServiceProvider で scoped 登録)。
 */
final class GoogleCalendarSyncService
{
    /** @var array<string, list<array{start: CarbonInterface, end: CarbonInterface}>> "{user_id}|{Y-m-d}" => 予定 */
    private array $busyCache = [];

    public function __construct(private readonly GoogleCalendarClient $client) {}

    /**
     * コーチが Google カレンダーで $date の日に予定を持っている時間帯。未連携・取得失敗なら空。
     *
     * @return list<array{start: CarbonInterface, end: CarbonInterface}>
     */
    public function busyIntervalsOn(User $coach, CarbonInterface $date): array
    {
        $credential = $coach->googleCredential;
        if ($credential === null) {
            return [];
        }

        $day = CarbonImmutable::parse($date)->startOfDay();
        $key = $coach->id.'|'.$day->format('Y-m-d');

        if (! array_key_exists($key, $this->busyCache)) {
            try {
                $this->busyCache[$key] = $this->client->busyIntervals($credential, $day, $day->addDay());
            } catch (Throwable $e) {
                report($e);
                $this->busyCache[$key] = [];
            }
        }

        return $this->busyCache[$key];
    }

    /**
     * コーチが [$start, $end) の間に Google カレンダーで予定を持っているか。
     */
    public function isBusy(User $coach, CarbonInterface $start, CarbonInterface $end): bool
    {
        foreach ($this->busyIntervalsOn($coach, $start) as $interval) {
            if ($interval['start']->lessThan($end) && $interval['end']->greaterThan($start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 予約が成立した面談を、担当コーチの Google カレンダーへ登録する。未連携のコーチなら何もしない。
     */
    public function createEventFor(Meeting $meeting): void
    {
        $meeting->loadMissing(['coach.googleCredential', 'student', 'enrollment.certification']);
        $credential = $meeting->coach?->googleCredential;
        if ($credential === null || $meeting->google_calendar_event_id !== null) {
            return;
        }

        try {
            $eventId = $this->client->insertEvent($credential, $this->eventFor($meeting));
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $meeting->forceFill(['google_calendar_event_id' => $eventId])->save();
    }

    /**
     * キャンセルされた面談の予定を、担当コーチの Google カレンダーから削除する。
     * 予定を登録していない面談・コーチが連携を解除している場合は何もしない。
     */
    public function deleteEventFor(Meeting $meeting): void
    {
        $meeting->loadMissing('coach.googleCredential');
        $credential = $meeting->coach?->googleCredential;
        if ($credential === null || $meeting->google_calendar_event_id === null) {
            return;
        }

        try {
            $this->client->deleteEvent($credential, $meeting->google_calendar_event_id);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $meeting->forceFill(['google_calendar_event_id' => null])->save();
    }

    private function eventFor(Meeting $meeting): GoogleCalendarEvent
    {
        $certificationName = $meeting->enrollment?->certification?->name;

        $description = implode("\n", array_filter([
            '受講生: '.$meeting->student?->name,
            $certificationName !== null ? '資格: '.$certificationName : null,
            '相談内容: '.$meeting->topic,
            $meeting->meeting_url_snapshot !== null ? '面談 URL: '.$meeting->meeting_url_snapshot : null,
            '面談詳細: '.route('meetings.show', $meeting),
        ]));

        return new GoogleCalendarEvent(
            summary: '【Certify LMS】'.$meeting->student?->name.' さんとの面談',
            description: $description,
            start: $meeting->scheduled_at,
            end: $meeting->scheduled_at->copy()->addHour(),
            location: $meeting->meeting_url_snapshot,
        );
    }
}
