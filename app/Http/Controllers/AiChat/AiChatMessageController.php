<?php

declare(strict_types=1);

namespace App\Http\Controllers\AiChat;

use App\Exceptions\AiChat\DailyLimitExceededException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiChat\StoreMessageRequest;
use App\Models\AiChatConversation;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * AI 相談のメッセージ送信(会話オーナーのみ)。画面の JS(chat-client.js)から JSON で呼ばれる。
 *
 * - 201: AI 応答に成功 → {user_message, assistant_message, conversation}
 *        (API キー未設定のときも 201 で、assistant_message は「利用できない」案内文の error)
 * - 502: AI 応答に失敗 → {message, upstream_status, user_message, assistant_message}。質問と失敗した応答は履歴に残る
 * - 429: その日の送信回数の上限 → 質問は保存しない
 * - 422: 入力エラー
 */
class AiChatMessageController extends Controller
{
    public function store(StoreMessageRequest $request, AiChatConversation $conversation, SendMessageAction $action): JsonResponse|RedirectResponse
    {
        try {
            $result = $action($conversation, $request->validated('content'));
        } catch (DailyLimitExceededException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 429);
            }

            return back()->with('error', $e->getMessage());
        }

        if (! $request->expectsJson()) {
            return redirect()->route('ai-chat.conversations.show', $conversation);
        }

        $payload = [
            'user_message' => $result->userMessage->toClientArray(),
            'assistant_message' => $result->assistantMessage->toClientArray(),
            'conversation' => AiChatConversationController::conversationPayload($result->conversation),
        ];

        if ($result->failure !== null) {
            return response()->json([
                'message' => $result->assistantMessage->errorText(),
                'upstream_status' => $result->failure->upstreamStatus,
                ...$payload,
            ], 502);
        }

        return response()->json($payload, 201);
    }
}
