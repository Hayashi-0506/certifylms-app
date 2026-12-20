<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use Illuminate\Support\Facades\Log;

/**
 * 会話のタイトルを、最初のやり取りの内容から AI に付けてもらう(S-A-02)。
 *
 * 失敗しても会話は続けられるため、例外は投げずに null を返す(仮タイトルのまま)。
 * タイトル付けの呼び出しは、受講生の 1 日の送信回数には数えない。
 */
final class TitleGenerator
{
    public const PROMPT_MARKER = '[会話タイトルの作成]';

    private const MAX_LENGTH = 30;

    public function __construct(private readonly AiChatLlmClient $client) {}

    public function generate(AiChatConversation $conversation, AiChatMessage $question, AiChatMessage $answer): ?string
    {
        $prompt = self::PROMPT_MARKER."\n"
            .'次の学習相談のやり取りに、内容が分かる日本語の短いタイトルを付けてください。'
            .self::MAX_LENGTH.' 文字以内で、タイトルだけを 1 行で出力してください(かぎかっこ・記号・説明は不要)。'."\n\n"
            .'受講生: '.mb_substr($question->content, 0, 500)."\n"
            .'AI: '.mb_substr($answer->content, 0, 500);

        try {
            $reply = $this->client->generate('', [['role' => 'user', 'text' => $prompt]]);
        } catch (AiChatLlmException $e) {
            Log::channel('ai-chat')->warning('AI 相談: タイトルの自動生成に失敗しました', [
                'conversation_id' => $conversation->id,
                'upstream_status' => $e->upstreamStatus,
                'error' => $e->detail(),
            ]);

            return null;
        }

        return self::sanitize($reply->text);
    }

    /**
     * AI の出力を 1 行のタイトルに整える。空になったら null。
     */
    public static function sanitize(string $text): ?string
    {
        $line = trim((string) strtok(trim($text), "\n"));
        $line = trim((string) preg_replace('/^[\s"\'「『#*`]+|[\s"\'」』*`]+$/u', '', $line));
        $line = mb_substr($line, 0, self::MAX_LENGTH);

        return $line === '' ? null : $line;
    }
}
