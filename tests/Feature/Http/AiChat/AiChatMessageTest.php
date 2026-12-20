<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\AiChatMessageMetric;
use App\Services\AiChat\FakeAiChatClient;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\AiChatTestHelpers;
use Tests\TestCase;

/**
 * AI 相談のメッセージ送受信(同期応答 / 失敗時に質問を残す / 1 日の上限 / API キー未設定 /
 * 直近の会話の引き継ぎ / 文脈の自動付与 / タイトル自動生成 / 運用観測メタデータ)を検証する。
 */
class AiChatMessageTest extends TestCase
{
    use AiChatTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeAi();
    }

    private function send(AiChatConversation $conversation, string $content = '二分探索とは?'): TestResponse
    {
        return $this->actingAs($conversation->user)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => $content]);
    }

    public function test_message_is_answered_synchronously_and_saved(): void
    {
        $conversation = AiChatConversation::factory()->create(['last_message_at' => now()->subDay()]);
        $this->ai->queueReply('範囲を **半分** に絞る探索です。', '二分探索の基本');

        $response = $this->send($conversation)->assertCreated();

        $response->assertJsonPath('user_message.role', 'user')
            ->assertJsonPath('user_message.content', '二分探索とは?')
            ->assertJsonPath('assistant_message.role', 'assistant')
            ->assertJsonPath('assistant_message.status', 'completed')
            ->assertJsonPath('assistant_message.content', '範囲を **半分** に絞る探索です。')
            ->assertJsonPath('conversation.title', '二分探索の基本');
        $this->assertStringNotContainsString('tokens', $response->getContent());

        $this->assertSame(
            [['user', '二分探索とは?', 'completed'], ['assistant', '範囲を **半分** に絞る探索です。', 'completed']],
            $conversation->messages()->get()->map(fn ($m) => [$m->role->value, $m->content, $m->status->value])->all(),
        );
        $this->assertTrue($conversation->refresh()->last_message_at->isToday());
    }

    public function test_observability_metadata_is_recorded_internally(): void
    {
        $conversation = AiChatConversation::factory()->create();

        $this->send($conversation, '質問')->assertCreated();

        $answer = $conversation->messages()->where('role', 'assistant')->sole();
        $metric = AiChatMessageMetric::query()->sole();
        $this->assertSame($answer->id, $metric->ai_chat_message_id);
        $this->assertSame(FakeAiChatClient::MODEL, $metric->model);
        $this->assertNotNull($metric->input_tokens);
        $this->assertNotNull($metric->output_tokens);
        $this->assertNotNull($metric->total_tokens);
        $this->assertSame('STOP', $metric->finish_reason);
        $this->assertGreaterThanOrEqual(0, $metric->response_time_ms);
        $this->assertNull($metric->upstream_status);
    }

    public function test_question_remains_when_ai_fails_and_can_be_resent(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->ai->failWith(503, 'The model is overloaded.');

        $this->send($conversation, '計算量は?')
            ->assertStatus(502)
            ->assertJsonPath('upstream_status', 503)
            ->assertJsonPath('user_message.content', '計算量は?')
            ->assertJsonPath('assistant_message.status', 'error')
            ->assertJsonPath('assistant_message.content', 'Gemini API が一時的に応答していません。少し待って再試行してください。');

        $failed = $conversation->messages()->get();
        $this->assertSame(['completed', 'error'], $failed->map(fn ($m) => $m->status->value)->all());
        $this->assertSame('HTTP 503: The model is overloaded.', $failed[1]->error_detail);
        $this->assertSame(503, AiChatMessageMetric::query()->sole()->upstream_status);

        // 同じ内容を送り直すと答えが返る。失敗したやり取りは AI への入力に含めない
        $fake = $this->useFakeAi()->queueReply('O(log n) です。');
        $this->send($conversation, '計算量は?')->assertCreated()->assertJsonPath('assistant_message.content', 'O(log n) です。');

        $this->assertSame([['role' => 'user', 'text' => '計算量は?']], $fake->calls[0]['contents']);
        $this->assertSame(4, $conversation->messages()->count());
    }

    public function test_failure_without_http_status_is_reported_with_null_upstream_status(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->ai->failWith(null, 'timeout');

        $this->send($conversation)
            ->assertStatus(502)
            ->assertJsonPath('upstream_status', null)
            ->assertJsonPath('assistant_message.content', 'AI が応答できませんでした。しばらく時間をおいて再試行してください。');
    }

    public function test_recent_conversation_is_passed_to_ai_up_to_history_limit(): void
    {
        config(['ai-chat.history_limit' => 4]);
        $conversation = AiChatConversation::factory()->create();
        foreach (['Q1', 'Q2', 'Q3'] as $q) {
            AiChatMessage::factory()->in($conversation)->fromStudent($q)->create();
            AiChatMessage::factory()->in($conversation)->fromAssistant('A'.substr($q, 1))->create();
        }
        AiChatMessage::factory()->in($conversation)->fromStudent('Q4')->create();
        AiChatMessage::factory()->in($conversation)->failed()->create();

        $this->send($conversation, 'Q5')->assertCreated();

        $this->assertSame([
            ['role' => 'user', 'text' => 'Q2'],
            ['role' => 'model', 'text' => 'A2'],
            ['role' => 'user', 'text' => 'Q3'],
            ['role' => 'model', 'text' => 'A3'],
            ['role' => 'user', 'text' => 'Q5'],
        ], $this->ai->calls[0]['contents']);
    }

    public function test_odd_history_limit_never_starts_with_ai_turn(): void
    {
        config(['ai-chat.history_limit' => 3]);
        $conversation = AiChatConversation::factory()->create();
        foreach (['Q1', 'Q2'] as $q) {
            AiChatMessage::factory()->in($conversation)->fromStudent($q)->create();
            AiChatMessage::factory()->in($conversation)->fromAssistant('A'.substr($q, 1))->create();
        }

        $this->send($conversation, 'Q3')->assertCreated();

        $this->assertSame(['user', 'model', 'user'], array_column($this->ai->calls[0]['contents'], 'role'));
        $this->assertSame('Q2', $this->ai->calls[0]['contents'][0]['text']);
    }

    public function test_section_context_is_added_to_system_instruction(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $section = $this->publishedSection($enrollment, '2.1 アルゴリズムの基本', "## 計算量\n\nO(log n): 二分探索");
        $conversation = AiChatConversation::factory()->forEnrollment($enrollment)->forSection($section)->create();

        $this->send($conversation)->assertCreated();

        $system = $this->ai->calls[0]['system'];
        $this->assertStringContainsString('学習補助 AI', $system);
        $this->assertStringContainsString('受講生が目指している資格: '.$enrollment->certification->name, $system);
        $this->assertStringContainsString('第1部 基礎理論 > 第2章 アルゴリズム > 2.1 アルゴリズムの基本', $system);
        $this->assertStringContainsString('O(log n): 二分探索', $system);
    }

    public function test_section_body_is_cut_to_configured_length(): void
    {
        config(['ai-chat.section_body_limit' => 10]);
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $section = $this->publishedSection($enrollment, '長い教材', str_repeat('あ', 10).'この先は送らない');
        $conversation = AiChatConversation::factory()->forEnrollment($enrollment)->forSection($section)->create();

        $this->send($conversation)->assertCreated();

        $system = $this->ai->calls[0]['system'];
        $this->assertStringContainsString(str_repeat('あ', 10).'…(以下省略)', $system);
        $this->assertStringNotContainsString('この先は送らない', $system);
    }

    public function test_unpublished_section_is_no_longer_added(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $section = $this->publishedSection($enrollment, '非公開になった教材');
        $conversation = AiChatConversation::factory()->forEnrollment($enrollment)->forSection($section)->create();
        $section->update(['status' => 'draft']);

        $this->send($conversation)->assertCreated();

        $this->assertStringNotContainsString('非公開になった教材', $this->ai->calls[0]['system']);
        $this->assertStringContainsString($enrollment->certification->name, $this->ai->calls[0]['system']);
    }

    public function test_certification_context_falls_back_to_default_enrollment(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $conversation = AiChatConversation::factory()->forStudent($student)->create();

        $this->send($conversation)->assertCreated();

        $this->assertStringContainsString('受講生が目指している資格: '.$enrollment->certification->name, $this->ai->calls[0]['system']);
    }

    public function test_general_conversation_has_no_certification(): void
    {
        $conversation = AiChatConversation::factory()->create();

        $this->send($conversation)->assertCreated();

        $this->assertStringContainsString('特定の資格に限らない全般の相談', $this->ai->calls[0]['system']);
    }

    public function test_daily_limit_blocks_sending_and_counts_failed_messages(): void
    {
        config(['ai-chat.daily_limit' => 2, 'ai-chat.auto_title' => false]);
        $conversation = AiChatConversation::factory()->create();

        $this->send($conversation, '1')->assertCreated();
        $this->ai->failWith(500);
        $this->send($conversation, '2')->assertStatus(502);

        $this->send($conversation, '3')
            ->assertStatus(429)
            ->assertJsonPath('message', '本日の AI 相談の利用上限に達しました。明日 0:00 以降に再度ご利用ください。');
        $this->assertSame(4, $conversation->messages()->count());
        $this->assertCount(2, $this->ai->calls);
    }

    public function test_daily_limit_is_per_student_across_conversations_and_resets_next_day(): void
    {
        config(['ai-chat.daily_limit' => 1]);
        $this->travelTo(now()->setTime(23, 50));
        $conversation = AiChatConversation::factory()->create();
        $another = AiChatConversation::factory()->forStudent($conversation->user)->create();
        $otherStudents = AiChatConversation::factory()->create();

        $this->send($conversation)->assertCreated();
        $this->send($another)->assertStatus(429);
        $this->send($otherStudents)->assertCreated();

        $this->travelTo(now()->addDay()->setTime(0, 0, 1));
        $this->send($another)->assertCreated();
    }

    public function test_daily_limit_also_applies_to_first_message_of_new_conversation(): void
    {
        config(['ai-chat.daily_limit' => 1]);
        $conversation = AiChatConversation::factory()->create();
        $this->send($conversation)->assertCreated();

        $this->actingAs($conversation->user)
            ->postJson(route('ai-chat.conversations.store'), ['message' => '新しい質問'])
            ->assertStatus(429);
        $this->actingAs($conversation->user)
            ->from(route('ai-chat.conversations.show', $conversation))
            ->post(route('ai-chat.conversations.store'), ['message' => '新しい質問'])
            ->assertRedirect(route('ai-chat.conversations.show', $conversation))
            ->assertSessionHas('error');

        $this->assertSame(1, AiChatConversation::query()->count());
        // 質問なしで会話を作るだけなら上限に関係なくできる
        $this->actingAs($conversation->user)->postJson(route('ai-chat.conversations.store'), [])->assertCreated();
    }

    public function test_student_is_told_ai_is_unavailable_when_api_key_is_missing(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->ai->notConfigured();

        $this->send($conversation, '質問')
            ->assertCreated()
            ->assertJsonPath('user_message.content', '質問')
            ->assertJsonPath('assistant_message.status', 'error')
            ->assertJsonPath('assistant_message.content', SendMessageAction::NOT_CONFIGURED_MESSAGE);

        $this->assertSame([], $this->ai->calls);
        $this->assertDatabaseCount('ai_chat_message_metrics', 0);
    }

    public function test_title_is_generated_after_first_answer_only(): void
    {
        $conversation = AiChatConversation::factory()->create(['title' => '仮タイトル']);
        $this->ai->queueReply('回答1', '「二分探索の計算量」', '回答2', 'ここは呼ばれない');

        $this->send($conversation, '1 回目')->assertCreated()->assertJsonPath('conversation.title', '二分探索の計算量');
        $this->send($conversation, '2 回目')->assertCreated()->assertJsonPath('conversation.title', '二分探索の計算量');

        $this->assertCount(3, $this->ai->calls);
        $this->assertSame('', $this->ai->calls[1]['system']);
        $this->assertStringContainsString('1 回目', $this->ai->calls[1]['contents'][0]['text']);
    }

    public function test_title_is_generated_on_first_success_after_failures(): void
    {
        $conversation = AiChatConversation::factory()->create(['title' => '仮タイトル']);
        AiChatMessage::factory()->in($conversation)->fromStudent('前回の質問')->create();
        AiChatMessage::factory()->in($conversation)->failed()->create();
        $this->ai->queueReply('回答', '新しいタイトル');

        $this->send($conversation)->assertCreated()->assertJsonPath('conversation.title', '新しいタイトル');
    }

    public function test_manually_edited_title_is_not_overwritten(): void
    {
        $conversation = AiChatConversation::factory()->titleEdited()->create(['title' => '自分で付けた']);

        $this->send($conversation)->assertCreated()->assertJsonPath('conversation.title', '自分で付けた');
        $this->assertCount(1, $this->ai->calls);
    }

    public function test_auto_title_can_be_disabled(): void
    {
        config(['ai-chat.auto_title' => false]);
        $conversation = AiChatConversation::factory()->create(['title' => '仮タイトル']);

        $this->send($conversation)->assertCreated()->assertJsonPath('conversation.title', '仮タイトル');
        $this->assertCount(1, $this->ai->calls);
    }

    public function test_title_generation_failure_keeps_provisional_title(): void
    {
        $conversation = AiChatConversation::factory()->create(['title' => '仮タイトル']);
        $this->ai->queueReply('回答', '   ');

        $this->send($conversation)->assertCreated()->assertJsonPath('conversation.title', '仮タイトル');
    }

    public function test_content_is_validated(): void
    {
        $conversation = AiChatConversation::factory()->create();

        $this->send($conversation, '')->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->send($conversation, '   ')->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->send($conversation, str_repeat('あ', 2001))->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->send($conversation, str_repeat('あ', 2000))->assertCreated();

        $this->assertSame(2, $conversation->messages()->count());
    }
}
