<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI 相談の機能スイッチ(config('ai-chat.enabled'))が OFF のとき、/ai-chat 配下を 404 にする Middleware。
 *
 * ウィジェット(layouts/app)とサイドバーの入口も同じスイッチで非表示になる。
 */
final class EnsureAiChatEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('ai-chat.enabled', false)) {
            abort(404);
        }

        return $next($request);
    }
}
