<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\AiChat\AiChatLlmClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI の API キーが未設定の環境で、/ai-chat 配下を AiChatNotConfiguredException(500)にする Middleware。
 *
 * 画面を開いた時点で「利用できない」旨のエラー画面を出し、質問が保存されたり送信回数に数えられたりしないようにする。
 */
final class EnsureAiChatConfigured
{
    public function __construct(private readonly AiChatLlmClient $client) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->client->ensureConfigured();

        return $next($request);
    }
}
