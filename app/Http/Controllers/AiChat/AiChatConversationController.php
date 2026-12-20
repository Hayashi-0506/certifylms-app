<?php

declare(strict_types=1);

namespace App\Http\Controllers\AiChat;

use App\Enums\AiChatMessageStatus;
use App\Exceptions\AiChat\DailyLimitExceededException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiChat\StoreConversationRequest;
use App\Http\Requests\AiChat\UpdateConversationRequest;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Services\AiChat\AiChatLlmClient;
use App\UseCases\AiChat\DestroyConversationAction;
use App\UseCases\AiChat\StoreConversationAction;
use App\UseCases\AiChat\UpdateConversationAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * AI 相談のフル画面と会話の操作(S-A-02、学習中の受講生のみ)。
 *
 * - index: 会話があれば最後に使った会話を開く(過去の相談をすぐ再開できる入口)。無ければ空状態の画面
 * - store: 画面のフォーム(新しい相談モーダル)からは会話画面へリダイレクト、
 *          ウィジェット(Accept: application/json)には JSON を返す(新規作成 201 / 同じ教材の会話を再開 200)
 * - show: 画面、またはウィジェットの履歴復元用の JSON
 */
class AiChatConversationController extends Controller
{
    public function index(Request $request, AiChatLlmClient $client): View|RedirectResponse
    {
        $this->authorize('viewAny', AiChatConversation::class);

        $latest = $request->user()->aiChatConversations()->orderByDesc('last_message_at')->first();
        if ($latest !== null) {
            return redirect()->route('ai-chat.conversations.show', $latest);
        }

        $this->warnIfNotConfigured($client);

        return view('ai-chat.empty-state');
    }

    public function store(StoreConversationRequest $request, StoreConversationAction $action): JsonResponse|RedirectResponse
    {
        try {
            $result = $action($request->user(), $request->section(), $request->validated('message'));
        } catch (DailyLimitExceededException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 429);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->expectsJson()) {
            $payload = ['conversation' => self::conversationPayload($result->conversation)];
            if ($result->sent !== null) {
                $payload['user_message'] = $result->sent->userMessage->toClientArray();
                $payload['assistant_message'] = $result->sent->assistantMessage->toClientArray();
            }

            return response()->json($payload, $result->created ? 201 : 200);
        }

        return redirect()->route('ai-chat.conversations.show', $result->conversation);
    }

    public function show(Request $request, AiChatConversation $conversation, AiChatLlmClient $client): View|JsonResponse
    {
        $this->authorize('view', $conversation);

        $conversation->load(['messages', 'section', 'enrollment.certification']);

        if ($request->expectsJson()) {
            return response()->json([
                'conversation' => self::conversationPayload($conversation),
                'messages' => $conversation->messages
                    ->reject(fn (AiChatMessage $m) => $m->status === AiChatMessageStatus::Pending)
                    ->map(fn (AiChatMessage $m) => $m->toClientArray())
                    ->values(),
            ]);
        }

        $this->warnIfNotConfigured($client);

        return view('ai-chat.show', ['conversation' => $conversation]);
    }

    public function update(UpdateConversationRequest $request, AiChatConversation $conversation, UpdateConversationAction $action): RedirectResponse
    {
        $action($conversation, $request->validated('title'));

        return redirect()
            ->route('ai-chat.conversations.show', $conversation)
            ->with('success', 'タイトルを変更しました。');
    }

    public function destroy(AiChatConversation $conversation, DestroyConversationAction $action): RedirectResponse
    {
        $this->authorize('delete', $conversation);

        $action($conversation);

        return redirect()
            ->route('ai-chat.index')
            ->with('success', '会話を削除しました。');
    }

    /**
     * @return array{id: string, title: string}
     */
    public static function conversationPayload(AiChatConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
        ];
    }

    /**
     * API キー未設定の環境では、画面を開いた時点で「利用できない」旨を案内する。
     */
    private function warnIfNotConfigured(AiChatLlmClient $client): void
    {
        if (! $client->isConfigured()) {
            session()->now('warning', 'AI の API キーが設定されていないため、AI 相談は現在ご利用いただけません。管理者にお問い合わせください。');
        }
    }
}
