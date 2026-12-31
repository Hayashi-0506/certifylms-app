<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Exceptions\AiChat\AiChatNotConfiguredException;

/**
 * 外部通信なしでダミー応答を返す実装(AI_CHAT_DRIVER=fake)。
 *
 * ローカルで Gemini の API キーなしに AI 相談の流れ(送信 → 応答 → タイトル自動生成)を確認するためのもの。
 * テストでは failWith() で失敗を、notConfigured() で API キー未設定を再現でき、calls で渡された入力を確かめられる。
 */
final class FakeAiChatClient implements AiChatLlmClient
{
    public const MODEL = 'fake-gemini';

    /** @var list<array{system: string, contents: list<array{role: string, text: string}>}> */
    public array $calls = [];

    private ?AiChatLlmException $failure = null;

    private bool $configured = true;

    /** @var list<string> */
    private array $queuedReplies = [];

    public function ensureConfigured(): void
    {
        if (! $this->configured) {
            throw new AiChatNotConfiguredException;
        }
    }

    public function model(): string
    {
        return self::MODEL;
    }

    public function generate(string $systemInstruction, array $contents): AiChatLlmReply
    {
        $this->ensureConfigured();
        $this->calls[] = ['system' => $systemInstruction, 'contents' => $contents];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $question = (string) (end($contents)['text'] ?? '');
        $text = array_shift($this->queuedReplies) ?? $this->defaultReply($question);

        return new AiChatLlmReply(
            text: $text,
            model: self::MODEL,
            inputTokens: mb_strlen($systemInstruction.$question),
            outputTokens: mb_strlen($text),
            totalTokens: mb_strlen($systemInstruction.$question.$text),
            finishReason: 'STOP',
        );
    }

    public function failWith(?int $upstreamStatus, string $message = 'fake failure'): self
    {
        $this->failure = new AiChatLlmException($message, $upstreamStatus);

        return $this;
    }

    public function notConfigured(): self
    {
        $this->configured = false;

        return $this;
    }

    public function queueReply(string ...$texts): self
    {
        array_push($this->queuedReplies, ...$texts);

        return $this;
    }

    private function defaultReply(string $question): string
    {
        // タイトル生成の依頼には、質問の冒頭をタイトルとして返す
        if (str_starts_with($question, TitleGenerator::PROMPT_MARKER)) {
            return 'ダミー: '.mb_substr(trim((string) preg_replace('/\s+/u', ' ', $this->lastQuestionIn($question))), 0, 20);
        }

        return "(ダミー応答です。AI_CHAT_DRIVER=fake のため Gemini には送っていません)\n\n"
            ."**ご質問**: {$question}\n\n"
            ."- ポイント 1: 用語の定義を確認しましょう\n"
            ."- ポイント 2: 具体例で手を動かしてみましょう\n";
    }

    private function lastQuestionIn(string $prompt): string
    {
        $lines = array_values(array_filter(explode("\n", $prompt), fn ($l) => str_starts_with($l, '受講生: ')));

        return $lines === [] ? '相談' : mb_substr($lines[0], mb_strlen('受講生: '));
    }
}
