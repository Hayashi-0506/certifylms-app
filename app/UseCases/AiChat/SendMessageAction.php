<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Exceptions\AiChat\AiChatLlmException;
use App\Exceptions\AiChat\DailyLimitExceededException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\User;
use App\Services\AiChat\AiChatLlmClient;
use App\Services\AiChat\AiChatPromptBuilder;
use App\Services\AiChat\TitleGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 受講生の質問を保存し、AI(Gemini)の応答をその場で取得して保存する Action(S-A-02)。
 *
 * 1. 1 日の送信回数の上限を確かめ、質問(completed)と AI 応答の枠(pending)を保存してコミットする。
 *    受講生の行を lockForUpdate して数えるため、同じ受講生が同時に送っても上限を超えない
 * 2. Gemini に送る(コミット後なので、AI が失敗しても質問は履歴に残る)
 *    - 成功: 応答を completed で保存
 *    - 失敗: 応答を error にし、error_detail に失敗内容を残す。受講生は同じ内容を送り直して再質問できる
 *    - API キー未設定: Gemini に送らず、「利用できない」案内文を error の応答として保存する
 * 3. 運用観測メタデータ(モデル名 / トークン数 / 応答時間)を ai_chat_message_metrics と ai-chat ログに残す
 * 4. 最初の応答に成功したら、AI にタイトルを付け直してもらう(受講生が手で直したタイトルは変えない)
 */
final class SendMessageAction
{
    public const NOT_CONFIGURED_MESSAGE = 'AI 相談は現在ご利用いただけません(AI の API キーが設定されていません)。管理者にお問い合わせください。';

    public function __construct(
        private readonly AiChatLlmClient $client,
        private readonly AiChatPromptBuilder $prompt,
        private readonly TitleGenerator $titles,
    ) {}

    /**
     * @throws DailyLimitExceededException
     */
    public function __invoke(AiChatConversation $conversation, string $content): SendMessageResult
    {
        [$question, $answer] = DB::transaction(function () use ($conversation, $content) {
            $student = User::query()->whereKey($conversation->user_id)->lockForUpdate()->firstOrFail();
            self::ensureWithinDailyLimit($student);

            $question = $conversation->messages()->create([
                'role' => AiChatMessageRole::User,
                'content' => $content,
                'status' => AiChatMessageStatus::Completed,
            ]);
            $answer = $conversation->messages()->create([
                'role' => AiChatMessageRole::Assistant,
                'content' => '',
                'status' => AiChatMessageStatus::Pending,
            ]);
            $conversation->forceFill(['last_message_at' => now()])->save();

            return [$question, $answer];
        });

        if (! $this->client->isConfigured()) {
            $answer->update([
                'content' => self::NOT_CONFIGURED_MESSAGE,
                'status' => AiChatMessageStatus::Error,
                'error_detail' => 'API キー未設定',
            ]);
            Log::channel('ai-chat')->warning('AI 相談: API キーが未設定のため AI に送りませんでした', [
                'conversation_id' => $conversation->id,
            ]);

            return new SendMessageResult($conversation, $question, $answer, notConfigured: true);
        }

        $startedAt = hrtime(true);
        try {
            $reply = $this->client->generate(
                $this->prompt->systemInstruction($conversation),
                $this->prompt->contents($conversation, $question),
            );
        } catch (AiChatLlmException $e) {
            $elapsed = self::elapsedMs($startedAt);
            $answer->update([
                'content' => '',
                'status' => AiChatMessageStatus::Error,
                'error_detail' => $e->detail(),
            ]);
            $answer->metric()->create([
                'model' => $this->client->model(),
                'response_time_ms' => $elapsed,
                'upstream_status' => $e->upstreamStatus,
            ]);
            Log::channel('ai-chat')->warning('AI 相談: AI 応答に失敗しました', [
                'conversation_id' => $conversation->id,
                'message_id' => $answer->id,
                'model' => $this->client->model(),
                'upstream_status' => $e->upstreamStatus,
                'response_time_ms' => $elapsed,
                'error' => $e->detail(),
            ]);

            return new SendMessageResult($conversation, $question, $answer, failure: $e);
        }

        $elapsed = self::elapsedMs($startedAt);
        $answer->update([
            'content' => $reply->text,
            'status' => AiChatMessageStatus::Completed,
            'error_detail' => null,
        ]);
        $answer->metric()->create([
            'model' => $reply->model,
            'input_tokens' => $reply->inputTokens,
            'output_tokens' => $reply->outputTokens,
            'total_tokens' => $reply->totalTokens,
            'response_time_ms' => $elapsed,
            'finish_reason' => $reply->finishReason,
        ]);
        Log::channel('ai-chat')->info('AI 相談: AI 応答を保存しました', [
            'conversation_id' => $conversation->id,
            'message_id' => $answer->id,
            'model' => $reply->model,
            'input_tokens' => $reply->inputTokens,
            'output_tokens' => $reply->outputTokens,
            'response_time_ms' => $elapsed,
            'finish_reason' => $reply->finishReason,
        ]);

        $this->retitleAfterFirstAnswer($conversation, $question, $answer);

        return new SendMessageResult($conversation->refresh(), $question, $answer->refresh());
    }

    /**
     * その日の送信回数が上限に達していたら DailyLimitExceededException。AI 応答に失敗した送信も数える。
     *
     * @throws DailyLimitExceededException
     */
    public static function ensureWithinDailyLimit(User $student): void
    {
        $limit = (int) config('ai-chat.daily_limit', 30);
        $sentToday = AiChatMessage::query()->sentByStudentOn($student, now())->count();

        if ($sentToday >= $limit) {
            throw new DailyLimitExceededException;
        }
    }

    private function retitleAfterFirstAnswer(AiChatConversation $conversation, AiChatMessage $question, AiChatMessage $answer): void
    {
        if (! config('ai-chat.auto_title', true) || $conversation->isTitleEditedByOwner()) {
            return;
        }

        $completedAnswers = $conversation->messages()
            ->where('role', AiChatMessageRole::Assistant->value)
            ->where('status', AiChatMessageStatus::Completed->value)
            ->count();
        if ($completedAnswers !== 1) {
            return;
        }

        $title = $this->titles->generate($conversation, $question, $answer);
        if ($title === null) {
            return;
        }

        // AI の応答を待っている間に受講生がタイトルを手で直していたら、そちらを優先する
        AiChatConversation::query()
            ->whereKey($conversation->id)
            ->whereNull('title_edited_at')
            ->update(['title' => $title]);
    }

    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
