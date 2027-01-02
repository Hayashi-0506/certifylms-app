<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AiChat;

use App\Exceptions\AiChat\AiChatLlmException;
use App\Exceptions\AiChat\AiChatNotConfiguredException;
use App\Services\AiChat\GeminiAiChatClient;
use App\Services\AiChat\TitleGenerator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Gemini API(generateContent)とのやり取りを Http::fake で再現して検証する。
 */
#[Group('external-api')]
class GeminiAiChatClientTest extends TestCase
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-lite:generateContent';

    private function client(?string $apiKey = 'test-key'): GeminiAiChatClient
    {
        return new GeminiAiChatClient(
            apiKey: $apiKey,
            model: 'gemini-2.5-flash-lite',
            baseUrl: 'https://generativelanguage.googleapis.com/v1beta/',
            timeout: 30,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function okBody(array $parts = [['text' => '回答です']]): array
    {
        return [
            'candidates' => [[
                'content' => ['role' => 'model', 'parts' => $parts],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 45, 'totalTokenCount' => 180],
            'modelVersion' => 'gemini-2.5-flash-lite-001',
        ];
    }

    public function test_sends_system_instruction_and_conversation_with_api_key_header(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->okBody())]);

        $reply = $this->client()->generate('あなたは学習補助 AI です。', [
            ['role' => 'user', 'text' => 'Q1'],
            ['role' => 'model', 'text' => 'A1'],
            ['role' => 'user', 'text' => 'Q2'],
        ]);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::ENDPOINT
                && $request->method() === 'POST'
                && $request->hasHeader('x-goog-api-key', 'test-key')
                && ! str_contains($request->url(), 'key=')
                && $request['systemInstruction'] === ['parts' => [['text' => 'あなたは学習補助 AI です。']]]
                && $request['contents'] === [
                    ['role' => 'user', 'parts' => [['text' => 'Q1']]],
                    ['role' => 'model', 'parts' => [['text' => 'A1']]],
                    ['role' => 'user', 'parts' => [['text' => 'Q2']]],
                ];
        });

        $this->assertSame('回答です', $reply->text);
        $this->assertSame('gemini-2.5-flash-lite-001', $reply->model);
        $this->assertSame(120, $reply->inputTokens);
        $this->assertSame(45, $reply->outputTokens);
        $this->assertSame(180, $reply->totalTokens);
        $this->assertSame('STOP', $reply->finishReason);
    }

    public function test_omits_empty_system_instruction(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->okBody())]);

        $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);

        Http::assertSent(fn (Request $request) => ! array_key_exists('systemInstruction', $request->data()));
    }

    public function test_joins_text_parts_and_skips_thoughts(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->okBody([
            ['text' => '考え中…', 'thought' => true],
            ['text' => '前半'],
            ['text' => '後半'],
        ]))]);

        $this->assertSame('前半後半', $this->client()->generate('', [['role' => 'user', 'text' => 'Q']])->text);
    }

    public function test_http_error_becomes_exception_with_upstream_status(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => ['code' => 429, 'message' => 'Resource exhausted']], 429)]);

        try {
            $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);
            $this->fail('例外が発生しませんでした');
        } catch (AiChatLlmException $e) {
            $this->assertSame(429, $e->upstreamStatus);
            $this->assertSame('HTTP 429: Resource exhausted', $e->detail());
        }
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function temporaryErrors(): array
    {
        return [
            '利用枠の超過(429)' => [429],
            '内部エラー(500)' => [500],
            '過負荷(503)' => [503],
        ];
    }

    #[DataProvider('temporaryErrors')]
    public function test_next_call_succeeds_after_temporary_error(int $status): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['error' => ['code' => $status, 'message' => 'Try again later']], $status)
            ->push($this->okBody())]);
        $client = $this->client();

        try {
            $client->generate('', [['role' => 'user', 'text' => 'Q']]);
            $this->fail('例外が発生しませんでした');
        } catch (AiChatLlmException $e) {
            $this->assertSame($status, $e->upstreamStatus);
        }
        // クライアントは自動では再試行しない(送り直すかどうかは呼び出し側が決める)
        Http::assertSentCount(1);

        $this->assertSame('回答です', $client->generate('', [['role' => 'user', 'text' => 'Q']])->text);
        Http::assertSentCount(2);
    }

    public function test_error_without_json_body_has_default_message(): void
    {
        Http::fake([self::ENDPOINT => Http::response('<html>Bad Gateway</html>', 502)]);

        try {
            $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);
            $this->fail('例外が発生しませんでした');
        } catch (AiChatLlmException $e) {
            $this->assertSame('HTTP 502: Gemini API がエラーを返しました。', $e->detail());
        }
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function emptyAnswers(): array
    {
        return [
            '本文のない 200' => [''],
            '候補が 0 件' => [['candidates' => []]],
            'content なし(トークン上限)' => [['candidates' => [['finishReason' => 'MAX_TOKENS']]]],
            '空白だけ' => [['candidates' => [['content' => ['parts' => [['text' => " \n "]]], 'finishReason' => 'STOP']]]],
            '思考過程だけ' => [['candidates' => [['content' => ['parts' => [['text' => '考え中…', 'thought' => true]]], 'finishReason' => 'STOP']]]],
        ];
    }

    #[DataProvider('emptyAnswers')]
    public function test_successful_status_with_empty_answer_is_failure(mixed $body): void
    {
        Http::fake([self::ENDPOINT => Http::response($body)]);

        $this->expectException(AiChatLlmException::class);
        $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);
    }

    public function test_answer_without_usage_metadata_is_accepted(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['candidates' => [['content' => ['parts' => [['text' => '回答です']]]]]])]);

        $reply = $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);

        $this->assertSame('回答です', $reply->text);
        $this->assertSame('gemini-2.5-flash-lite', $reply->model);
        $this->assertNull($reply->inputTokens);
        $this->assertNull($reply->outputTokens);
        $this->assertNull($reply->finishReason);
    }

    public function test_request_has_timeout(): void
    {
        $timeout = null;
        Http::fake(function (Request $request, array $options) use (&$timeout) {
            $timeout = $options['timeout'];

            return Http::response($this->okBody());
        });

        $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);

        $this->assertSame(30, $timeout);
    }

    public function test_connection_failure_becomes_exception_without_status(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        try {
            $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);
            $this->fail('例外が発生しませんでした');
        } catch (AiChatLlmException $e) {
            $this->assertNull($e->upstreamStatus);
            $this->assertStringContainsString('Operation timed out', $e->detail());
        }
    }

    public function test_blocked_prompt_or_empty_answer_is_failure(): void
    {
        Http::fakeSequence()
            ->push(['promptFeedback' => ['blockReason' => 'SAFETY']])
            ->push(['candidates' => [['content' => ['parts' => []], 'finishReason' => 'SAFETY']]]);

        foreach (['質問がブロックされました: SAFETY', 'finishReason: SAFETY'] as $expected) {
            try {
                $this->client()->generate('', [['role' => 'user', 'text' => 'Q']]);
                $this->fail('例外が発生しませんでした');
            } catch (AiChatLlmException $e) {
                $this->assertNull($e->upstreamStatus);
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function test_missing_api_key_throws_not_configured_exception_and_never_calls_gemini(): void
    {
        Http::fake();

        foreach ([null, '', '  '] as $key) {
            try {
                $this->client($key)->generate('', [['role' => 'user', 'text' => 'Q']]);
                $this->fail('例外が発生しませんでした');
            } catch (AiChatNotConfiguredException $e) {
                $this->assertSame(500, $e->getStatusCode());
            }
        }

        Http::assertNothingSent();
    }

    public function test_default_model_and_daily_limit(): void
    {
        $this->assertSame('gemini-2.5-flash-lite', config('ai-chat.gemini.model'));
        $this->assertSame(50, config('ai-chat.daily_limit'));
    }

    public function test_title_is_sanitized_to_one_short_line(): void
    {
        $this->assertSame('二分探索の計算量', TitleGenerator::sanitize("「二分探索の計算量」\n補足: …"));
        $this->assertSame('見出し', TitleGenerator::sanitize('## **見出し**'));
        $this->assertSame(30, mb_strlen((string) TitleGenerator::sanitize(str_repeat('あ', 50))));
        $this->assertNull(TitleGenerator::sanitize("  \n "));
    }
}
