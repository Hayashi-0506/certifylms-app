<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Exceptions\AiChat\AiChatNotConfiguredException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gemini API(models/{model}:generateContent)で AI 応答を得る実装。
 *
 * - API キーは x-goog-api-key ヘッダで渡す(URL に載せない = ログやエラーに残さない)
 * - API キーが未設定なら送らずに AiChatNotConfiguredException(500)
 * - 同期応答のみ(ストリーミングはスコープ外)。timeout 秒を超えたら失敗
 * - 2xx 以外・接続失敗・本文が空(安全フィルタでブロック等)はすべて AiChatLlmException にする
 */
final class GeminiAiChatClient implements AiChatLlmClient
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly float $timeout,
    ) {}

    public function ensureConfigured(): void
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            Log::channel('ai-chat')->warning('AI 相談: GEMINI_API_KEY が未設定のため利用できません');

            throw new AiChatNotConfiguredException;
        }
    }

    public function model(): string
    {
        return $this->model;
    }

    public function generate(string $systemInstruction, array $contents): AiChatLlmReply
    {
        $this->ensureConfigured();

        $payload = [
            'contents' => array_map(fn (array $c) => [
                'role' => $c['role'],
                'parts' => [['text' => $c['text']]],
            ], $contents),
        ];
        if (trim($systemInstruction) !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
        }

        try {
            $response = Http::withHeaders(['x-goog-api-key' => (string) $this->apiKey])
                ->acceptJson()
                ->timeout((int) ceil($this->timeout))
                ->post($this->endpoint(), $payload);
        } catch (ConnectionException $e) {
            throw new AiChatLlmException('Gemini API に接続できませんでした: '.$e->getMessage());
        }

        if (! $response->successful()) {
            throw new AiChatLlmException($this->errorMessage($response), $response->status());
        }

        return $this->parse($response);
    }

    private function endpoint(): string
    {
        return rtrim($this->baseUrl, '/').'/models/'.rawurlencode($this->model).':generateContent';
    }

    private function errorMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) && $message !== '' ? $message : 'Gemini API がエラーを返しました。';
    }

    private function parse(Response $response): AiChatLlmReply
    {
        $blockReason = $response->json('promptFeedback.blockReason');
        $candidate = $response->json('candidates.0');

        if (! is_array($candidate)) {
            throw new AiChatLlmException(
                is_string($blockReason) ? '質問がブロックされました: '.$blockReason : 'Gemini API の応答に候補がありません。'
            );
        }

        // 思考過程(thought: true)のパートは本文に含めない
        $text = collect($candidate['content']['parts'] ?? [])
            ->filter(fn ($part) => is_array($part) && ! ($part['thought'] ?? false) && is_string($part['text'] ?? null))
            ->pluck('text')
            ->implode('');

        $finishReason = is_string($candidate['finishReason'] ?? null) ? $candidate['finishReason'] : null;

        if (trim($text) === '') {
            throw new AiChatLlmException('Gemini API の応答が空でした(finishReason: '.($finishReason ?? '不明').')。');
        }

        $usage = $response->json('usageMetadata') ?? [];
        $int = fn (string $key) => isset($usage[$key]) && is_numeric($usage[$key]) ? (int) $usage[$key] : null;

        return new AiChatLlmReply(
            text: $text,
            model: is_string($response->json('modelVersion')) ? $response->json('modelVersion') : $this->model,
            inputTokens: $int('promptTokenCount'),
            outputTokens: $int('candidatesTokenCount'),
            totalTokens: $int('totalTokenCount'),
            finishReason: $finishReason,
        );
    }
}
