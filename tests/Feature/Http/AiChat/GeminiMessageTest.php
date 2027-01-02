<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Services\AiChat\TitleGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AiChatTestHelpers;
use Tests\TestCase;

/**
 * 本番と同じ Gemini の実装(AI_CHAT_DRIVER=gemini)で、メッセージの送信から保存までを通して検証する。
 *
 * Gemini への HTTP だけを Http::fake で差し替え、実際に送る内容(プロンプト構造)と、失敗したときの画面への応答を確かめる。
 * AI の実装によらない振る舞い(上限・履歴・タイトルなど)は、FakeAiChatClient を使う AiChatMessageTest で確かめる。
 */
#[Group('external-api')]
class GeminiMessageTest extends TestCase
{
    use AiChatTestHelpers, RefreshDatabase;

    private const API = 'https://generativelanguage.googleapis.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai-chat.driver' => 'gemini',
            'ai-chat.gemini.api_key' => 'secret-api-key',
            'ai-chat.auto_title' => false,
        ]);
    }

    private function send(AiChatConversation $conversation, string $content): TestResponse
    {
        return $this->actingAs($conversation->user)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => $content]);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(string $text): array
    {
        return [
            'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 45, 'totalTokenCount' => 165],
            'modelVersion' => 'gemini-2.5-flash-lite-001',
        ];
    }

    /**
     * @return list<array<string, mixed>> Gemini へ送った本文(送った順)
     */
    private function sentPayloads(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    public function test_prompt_has_system_instruction_context_and_conversation(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $section = $this->publishedSection($enrollment);
        $conversation = AiChatConversation::factory()->forEnrollment($enrollment)->forSection($section)->create();
        AiChatMessage::factory()->in($conversation)->fromStudent('二分探索とは?')->create();
        AiChatMessage::factory()->in($conversation)->fromAssistant('半分に絞る探索です。')->create();
        Http::fake([self::API => Http::response($this->answer('O(log n) です。'))]);

        $this->send($conversation, '計算量は?')
            ->assertCreated()
            ->assertJsonPath('assistant_message.status', 'completed')
            ->assertJsonPath('assistant_message.content', 'O(log n) です。');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/models/gemini-2.5-flash-lite:generateContent')
            && $request->hasHeader('x-goog-api-key', 'secret-api-key'));

        $payload = $this->sentPayloads()[0];
        $this->assertEqualsCanonicalizing(['systemInstruction', 'contents'], array_keys($payload));
        // 固定の指示 → 受講生の学習コンテキスト(資格・教材の見出し)の順
        $this->assertSame(
            trim(config('ai-chat.system_prompt'))."\n\n## 受講生の学習コンテキスト\n"
                ."- 受講生が目指している資格: {$enrollment->certification->name}\n"
                ."- 受講生がいま読んでいる教材: 第1部 基礎理論 > 第2章 アルゴリズム > 2.1 アルゴリズムの基本\n"
                .'- 渡しているのは教材の見出しだけです(本文は含みません)。この見出しの学習範囲を踏まえて回答してください。',
            $payload['systemInstruction']['parts'][0]['text'],
        );
        // これまでの会話 → 今回の質問の順
        $this->assertSame([
            ['role' => 'user', 'parts' => [['text' => '二分探索とは?']]],
            ['role' => 'model', 'parts' => [['text' => '半分に絞る探索です。']]],
            ['role' => 'user', 'parts' => [['text' => '計算量は?']]],
        ], $payload['contents']);

        $saved = $conversation->messages()->get()->last();
        $this->assertSame('gemini-2.5-flash-lite-001', $saved->model);
        $this->assertSame(120, $saved->input_tokens);
        $this->assertSame(45, $saved->output_tokens);
    }

    public function test_resending_after_temporary_error_succeeds(): void
    {
        $conversation = AiChatConversation::factory()->create();
        Http::fake([self::API => Http::sequence()
            ->push(['error' => ['code' => 503, 'message' => 'The model is overloaded.']], 503)
            ->push($this->answer('O(log n) です。'))]);

        $this->send($conversation, '計算量は?')
            ->assertStatus(502)
            ->assertJsonPath('upstream_status', 503)
            ->assertJsonPath('assistant_message.status', 'error');
        $this->send($conversation, '計算量は?')
            ->assertCreated()
            ->assertJsonPath('assistant_message.content', 'O(log n) です。');

        // 1 回の送信で Gemini を呼ぶのは 1 回だけ。失敗した質問は、送り直したときの入力に重ねない
        $payloads = $this->sentPayloads();
        $this->assertCount(2, $payloads);
        $this->assertSame([['role' => 'user', 'parts' => [['text' => '計算量は?']]]], $payloads[1]['contents']);
        $this->assertSame(
            ['completed', 'error', 'completed', 'completed'],
            $conversation->messages()->get()->map(fn (AiChatMessage $m) => $m->status->value)->all(),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function failures(): array
    {
        return [
            '通信エラー' => ['timeout', 'Operation timed out'],
            '空応答' => ['empty', 'finishReason: MAX_TOKENS'],
            '質問のブロック' => ['blocked', '質問がブロックされました: SAFETY'],
        ];
    }

    #[DataProvider('failures')]
    public function test_failure_keeps_question_and_returns_error(string $kind, string $detail): void
    {
        $conversation = AiChatConversation::factory()->create();
        Http::fake([self::API => match ($kind) {
            'timeout' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            'empty' => Http::response(['candidates' => [['content' => ['role' => 'model'], 'finishReason' => 'MAX_TOKENS']]]),
            'blocked' => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']]),
        }]);

        $response = $this->send($conversation, '計算量は?')
            ->assertStatus(502)
            ->assertJsonPath('upstream_status', null)
            ->assertJsonPath('user_message.content', '計算量は?')
            ->assertJsonPath('assistant_message.content', 'AI が応答できませんでした。しばらく時間をおいて再試行してください。');

        [$question, $failed] = $conversation->messages()->get()->all();
        $this->assertSame('completed', $question->status->value);
        $this->assertSame('error', $failed->status->value);
        $this->assertStringContainsString($detail, $failed->error_detail);
        // 内部のエラー内容と API キーは、受講生に見せない
        $this->assertStringNotContainsString($detail, $response->json('message').$response->json('assistant_message.content'));
        $this->assertStringNotContainsString('secret-api-key', $response->getContent().$failed->error_detail);
    }

    public function test_title_is_requested_separately_and_its_failure_does_not_break_the_answer(): void
    {
        config(['ai-chat.auto_title' => true]);
        $conversation = AiChatConversation::factory()->create(['title' => '仮タイトル']);
        Http::fake([self::API => Http::sequence()
            ->push($this->answer('O(log n) です。'))
            ->push(['error' => ['code' => 429, 'message' => 'Resource exhausted']], 429)]);

        $this->send($conversation, '計算量は?')
            ->assertCreated()
            ->assertJsonPath('assistant_message.content', 'O(log n) です。')
            ->assertJsonPath('conversation.title', '仮タイトル');

        $payloads = $this->sentPayloads();
        $this->assertCount(2, $payloads);
        $this->assertArrayNotHasKey('systemInstruction', $payloads[1]);
        $prompt = $payloads[1]['contents'][0]['parts'][0]['text'];
        $this->assertStringStartsWith(TitleGenerator::PROMPT_MARKER, $prompt);
        $this->assertStringContainsString("受講生: 計算量は?\nAI: O(log n) です。", $prompt);
    }

    public function test_gemini_is_not_called_without_api_key(): void
    {
        config(['ai-chat.gemini.api_key' => null]);
        $conversation = AiChatConversation::factory()->create();
        Http::fake();

        $this->send($conversation, '計算量は?')->assertStatus(500);

        Http::assertNothingSent();
        $this->assertSame(0, $conversation->messages()->count());
    }
}
