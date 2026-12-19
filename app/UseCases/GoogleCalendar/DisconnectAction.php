<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use Throwable;

/**
 * コーチの Google カレンダー連携を解除するユースケース。
 *
 * LMS 側の連携情報(トークン)を削除したうえで、Google 側の許可も取り消す。
 * Google への取り消しに失敗しても、LMS 側の解除は成立させる(トークンは削除済みなので LMS からは二度と使われない。失敗は report のみ)。
 * 連携中に Google カレンダーへ登録した面談の予定は削除しない(面談設定タブの案内文どおり)。
 * 未連携のコーチが呼んでも何もしない。
 */
final class DisconnectAction
{
    public function __construct(private readonly GoogleCalendarClient $client) {}

    public function __invoke(User $coach): void
    {
        $credential = $coach->googleCredential()->first();
        if ($credential === null) {
            return;
        }

        $credential->delete();
        $coach->unsetRelation('googleCredential');

        try {
            $this->client->revoke($credential);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
