<?php

declare(strict_types=1);

namespace App\Exceptions\Auth;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InvalidInvitationTokenException extends HttpException
{
    public function __construct(
        string $message = '招待リンクが無効または期限切れです。管理者へお問い合わせください。',
        ?\Throwable $previous = null,
    ) {
        parent::__construct(410, $message, $previous);
    }

    /**
     * 画面からの送信では、招待 URL を開いたときと同じ案内画面を 410 で返す(JSON では既定のエラー応答)。
     */
    public function render(Request $request): ?Response
    {
        if ($request->expectsJson()) {
            return null;
        }

        return response()->view('auth.invitation-invalid', [], $this->getStatusCode());
    }
}
