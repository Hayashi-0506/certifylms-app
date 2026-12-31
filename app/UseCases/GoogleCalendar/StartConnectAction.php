<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleOAuthState;

/**
 * コーチの Google カレンダー連携を始めるユースケース。state を組み立て、Google の同意画面の URL を返す。
 *
 * 連携後の戻り先は LMS 内のパスだけを受け付ける(オープンリダイレクト対策)。
 * 未指定・LMS 外を指す値・不正な形式の場合は、既定の面談設定タブに置き換える。
 */
final class StartConnectAction
{
    private const MAX_PATH_LENGTH = 255;

    public function __construct(private readonly GoogleCalendarClient $client) {}

    public function __invoke(User $coach, mixed $redirectPath): string
    {
        $state = new GoogleOAuthState(
            coachId: $coach->id,
            redirectPath: $this->isInternalPath($redirectPath)
                ? $redirectPath
                : route('settings.profile.edit', ['tab' => 'meeting'], absolute: false),
        );

        return $this->client->authorizationUrl($state->toJson());
    }

    /**
     * 「/」で始まり、「//」や「/\」で始まらず、制御文字・バックスラッシュを含まない(ブラウザが別ホストと解釈しない)パスか。
     */
    private function isInternalPath(mixed $path): bool
    {
        return is_string($path)
            && mb_strlen($path) <= self::MAX_PATH_LENGTH
            && preg_match('#\A/(?!/)[^\\\\\p{Cc}]*\z#u', $path) === 1;
    }
}
