<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * 学習中(in_progress)でない受講生が追加面談を購入しようとしたときの例外(HTTP 403)。
 *
 * 画面からの操作では、直前の画面へ戻して Flash error で理由を表示する(Handler は 403 を対象にしないので、ここで変換する)。
 * JSON では既定の 403 + {message} を返す。
 */
final class UserNotInProgressException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(403, '追加面談を購入できるのは、学習中の受講生のみです。', $previous);
    }

    public function render(Request $request): ?RedirectResponse
    {
        if ($request->expectsJson()) {
            return null;
        }

        $previous = url()->previous(route('dashboard.index'));

        // 直前が面談回数の画面だと、戻った先でも拒否される(購入画面なら無限にリダイレクトする)ので、ダッシュボードへ戻す
        if (Str::startsWith($previous, url('meeting-quota'))) {
            $previous = route('dashboard.index');
        }

        return redirect()->to($previous)->with('error', $this->getMessage());
    }
}
