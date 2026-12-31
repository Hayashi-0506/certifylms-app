<?php

declare(strict_types=1);

namespace App\Exceptions\GoogleCalendar;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Google カレンダー連携(OAuth)の callback を受け付けられないことを表す例外(HTTP 400)。
 *
 * - stateMismatch: state が不正、または連携を始めたコーチとログイン中のコーチが一致しない
 * - missingRefreshToken: Google から永続トークン(refresh_token)が返されず、連携を維持できない
 *
 * いずれも連携情報は保存しない。
 */
final class GoogleOAuthException extends HttpException
{
    public static function stateMismatch(): self
    {
        return new self(400, 'Google カレンダー連携のリクエストを確認できませんでした。面談設定からもう一度連携してください。');
    }

    public static function missingRefreshToken(): self
    {
        return new self(400, 'Google から連携の継続に必要な情報(refresh_token)を取得できませんでした。面談設定からもう一度連携してください。');
    }
}
