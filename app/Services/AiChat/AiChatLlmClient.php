<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Exceptions\AiChat\AiChatNotConfiguredException;

/**
 * AI 相談の LLM 呼び出し口(S-A-02)。実装は config('ai-chat.driver') で切り替える。
 *
 * - GeminiAiChatClient: Gemini API(generateContent、同期応答)
 * - FakeAiChatClient: 外部通信なしのダミー応答(ローカル確認・テスト用)
 */
interface AiChatLlmClient
{
    /**
     * API キー等、呼び出しに必要な設定が揃っていることを確かめる。
     *
     * @throws AiChatNotConfiguredException 揃っていないとき(500)
     */
    public function ensureConfigured(): void;

    /**
     * 使うモデル名(ai_chat_messages.model に残す)。
     */
    public function model(): string;

    /**
     * 会話の続きを生成する。
     *
     * @param string $systemInstruction システムプロンプト(受講生の文脈を含む)
     * @param list<array{role: 'user'|'model', text: string}> $contents 直近の会話 + 今回の質問(最後は必ず user)
     *
     * @throws AiChatLlmException 応答を得られなかったとき
     * @throws AiChatNotConfiguredException API キーが未設定のとき
     */
    public function generate(string $systemInstruction, array $contents): AiChatLlmReply;
}
