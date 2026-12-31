<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * AI の API キー(GEMINI_API_KEY)が未設定で、AI 相談を利用できないことを表す例外(500)。
 *
 * 画面では「利用できない」旨のエラー画面を出す。JSON では既定の {message}(500)を返す。
 */
class AiChatNotConfiguredException extends HttpException
{
    public const MESSAGE = 'AI 相談は現在ご利用いただけません(AI の API キーが設定されていません)。管理者にお問い合わせください。';

    public function __construct()
    {
        parent::__construct(500, self::MESSAGE);
    }

    public function render(Request $request): ?Response
    {
        return $request->expectsJson()
            ? null
            : response()->view('errors.ai-chat-not-configured', ['message' => $this->getMessage()], $this->getStatusCode());
    }
}
