<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Enums\AiChatMessageStatus;
use App\Exceptions\AiChat\AiChatNotConfiguredException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Enrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AiChatTestHelpers;
use Tests\TestCase;

/**
 * AI 相談の会話の管理(一覧 / 作成 / 詳細 / タイトル編集 / 削除)とコンテキストの決まり方を検証する。
 */
#[Group('external-api')]
class AiChatConversationTest extends TestCase
{
    use AiChatTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->useFakeAi();
    }

    public function test_index_shows_empty_state_when_student_has_no_conversation(): void
    {
        $student = $this->learningStudent();

        $this->actingAs($student)->get(route('ai-chat.index'))
            ->assertOk()
            ->assertViewIs('ai-chat.empty-state')
            ->assertSee('まだ相談履歴はありません');
    }

    public function test_index_reopens_most_recently_used_conversation(): void
    {
        $student = $this->learningStudent();
        AiChatConversation::factory()->forStudent($student)->create(['last_message_at' => now()->subDay()]);
        $recent = AiChatConversation::factory()->forStudent($student)->create(['last_message_at' => now()->subMinute()]);
        AiChatConversation::factory()->create(['last_message_at' => now()]); // 他の受講生の会話

        $this->actingAs($student)->get(route('ai-chat.index'))
            ->assertRedirect(route('ai-chat.conversations.show', $recent));
    }

    public function test_show_renders_conversation_with_history_and_messages(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create(['title' => '二分探索の相談']);
        AiChatMessage::factory()->in($conversation)->fromStudent('二分探索とは?')->create();
        AiChatMessage::factory()->in($conversation)->fromAssistant('範囲を半分に絞る探索です。')->create();
        AiChatMessage::factory()->in($conversation)->fromStudent('計算量は?')->create();
        AiChatMessage::factory()->in($conversation)->failed('HTTP 503: overloaded')->create();

        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()
            ->assertSeeInOrder(['二分探索の相談', '二分探索とは?', '範囲を半分に絞る探索です。', '計算量は?', 'Gemini API が一時的に応答していません。'])
            ->assertSee('全般相談');
    }

    public function test_show_as_json_returns_messages_for_widget_without_metadata(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create();
        AiChatMessage::factory()->in($conversation)->fromStudent('質問')->create();
        AiChatMessage::factory()->in($conversation)->fromAssistant('回答')->withMetadata('gemini-x')->create();
        AiChatMessage::factory()->in($conversation)->fromStudent('もう一つ')->create();
        AiChatMessage::factory()->in($conversation)->failed('HTTP 429: quota')->create();
        AiChatMessage::factory()->in($conversation)->state(['role' => 'assistant', 'content' => '', 'status' => AiChatMessageStatus::Pending->value])->create();

        $response = $this->actingAs($student)->getJson(route('ai-chat.conversations.show', $conversation))->assertOk();

        $response->assertJsonPath('conversation.id', $conversation->id)
            ->assertJsonCount(4, 'messages')
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.1.content', '回答')
            ->assertJsonPath('messages.3.status', 'error')
            ->assertJsonPath('messages.3.content', 'Gemini API のリクエスト制限に達しました。1 分ほど待って再試行してください。');
        $this->assertStringNotContainsString('output_tokens', $response->getContent());
        $this->assertStringNotContainsString('response_time_ms', $response->getContent());
        $this->assertStringNotContainsString('gemini-x', $response->getContent());
    }

    public function test_full_screen_form_without_message_creates_conversation_and_redirects(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);

        $response = $this->actingAs($student)->post(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => '']);

        $conversation = AiChatConversation::query()->sole();
        $response->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->assertSame($student->id, $conversation->user_id);
        $this->assertSame('新しい相談', $conversation->title);
        $this->assertSame($enrollment->id, $conversation->enrollment_id);
        $this->assertNull($conversation->section_id);
        $this->assertSame(0, AiChatMessage::query()->count());
        $this->assertSame([], $this->ai->calls);
    }

    public function test_full_screen_form_with_first_message_gets_ai_answer_before_redirect(): void
    {
        $student = $this->learningStudent();
        $this->ai->queueReply('二分探索は範囲を半分に絞ります。', '二分探索の計算量');

        $this->actingAs($student)->post(route('ai-chat.conversations.store'), [
            'source' => 'full-screen',
            'message' => '二分探索の計算量を教えて',
        ])->assertRedirect();

        $conversation = AiChatConversation::query()->sole();
        $this->assertSame('二分探索の計算量', $conversation->title);
        $this->assertSame(
            [['user', '二分探索の計算量を教えて', 'completed'], ['assistant', '二分探索は範囲を半分に絞ります。', 'completed']],
            $conversation->messages->map(fn ($m) => [$m->role->value, $m->content, $m->status->value])->all(),
        );
    }

    public function test_full_screen_form_keeps_question_when_ai_fails(): void
    {
        $student = $this->learningStudent();
        $this->ai->failWith(503);

        $this->actingAs($student)->post(route('ai-chat.conversations.store'), ['message' => '質問です'])->assertRedirect();

        $conversation = AiChatConversation::query()->sole();
        $this->assertSame('質問です', $conversation->title);
        $this->assertSame(['completed', 'error'], $conversation->messages->map(fn ($m) => $m->status->value)->all());
    }

    public function test_widget_creates_general_conversation_as_json(): void
    {
        $student = $this->learningStudent();

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget'])
            ->assertCreated()
            ->assertJsonPath('conversation.id', AiChatConversation::query()->sole()->id)
            ->assertJsonPath('conversation.title', '新しい相談');

        $this->assertNull(AiChatConversation::query()->sole()->enrollment_id);
    }

    public function test_widget_from_section_creates_conversation_with_section_and_its_enrollment(): void
    {
        $student = $this->learningStudent();
        $default = $this->enrollAsDefault($student);
        $other = Enrollment::factory()->learning()->create(['user_id' => $student->id]);
        $section = $this->publishedSection($other, '3.1 CPU の動作');

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'section_id' => $section->id])
            ->assertCreated()
            ->assertJsonPath('conversation.title', '3.1 CPU の動作');

        $conversation = AiChatConversation::query()->sole();
        $this->assertSame($section->id, $conversation->section_id);
        $this->assertSame($other->id, $conversation->enrollment_id);
        $this->assertNotSame($default->id, $conversation->enrollment_id);
    }

    public function test_widget_from_same_section_reopens_existing_conversation(): void
    {
        $student = $this->learningStudent();
        $section = $this->publishedSection($this->enrollAsDefault($student));
        $old = AiChatConversation::factory()->forStudent($student)->forSection($section)->create(['last_message_at' => now()->subDays(2)]);
        $latest = AiChatConversation::factory()->forStudent($student)->forSection($section)->create(['last_message_at' => now()->subHour()]);
        // 他の受講生の同じ教材の会話は再開しない
        AiChatConversation::factory()->forSection($section)->create(['last_message_at' => now()]);

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'section_id' => $section->id])
            ->assertOk()
            ->assertJsonPath('conversation.id', $latest->id);

        $this->assertSame(2, $student->aiChatConversations()->count());
        $this->assertNotSame($old->id, $latest->id);
    }

    public function test_general_conversations_are_created_every_time(): void
    {
        $student = $this->learningStudent();

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget'])->assertCreated();
        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget'])->assertCreated();

        $this->assertSame(2, $student->aiChatConversations()->count());
    }

    public function test_page_does_not_show_response_time_and_tokens(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create();
        AiChatMessage::factory()->in($conversation)->fromAssistant('回答')->withMetadata('gemini-x')->create();

        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()
            ->assertSee('回答')
            ->assertDontSee('1.2 s')
            ->assertDontSee('345 tokens')
            ->assertDontSee('gemini-x');
    }

    public function test_section_id_must_be_ulid_of_existing_section(): void
    {
        $student = $this->learningStudent();

        foreach (['abc', '01HZZZZZZZZZZZZZZZZZZZZZZZ'] as $id) {
            $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['section_id' => $id])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('section_id');
        }
        $this->assertSame(0, AiChatConversation::query()->count());
    }

    public function test_unpublished_section_is_accepted(): void
    {
        $student = $this->learningStudent();
        $section = $this->publishedSection($this->enrollAsDefault($student));
        $section->update(['status' => 'draft']);

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['section_id' => $section->id])
            ->assertCreated();
        $this->assertSame($section->id, AiChatConversation::query()->sole()->section_id);
    }

    public function test_section_of_passed_certification_is_accepted(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $enrollment->update(['status' => 'passed']);

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['section_id' => $this->publishedSection($enrollment)->id])
            ->assertCreated();
        $this->assertSame($enrollment->id, AiChatConversation::query()->sole()->enrollment_id);
    }

    public function test_section_without_learning_or_passed_enrollment_is_forbidden(): void
    {
        $student = $this->learningStudent();
        $failed = $this->enrollAsDefault($student);
        $failedSection = $this->publishedSection($failed);
        $failed->update(['status' => 'failed']);
        $othersSection = $this->publishedSection(Enrollment::factory()->learning()->create());
        // 学習中止になる前に作った会話があっても再開できない
        AiChatConversation::factory()->forEnrollment($failed)->forSection($failedSection)->create();

        foreach ([$failedSection, $othersSection] as $section) {
            $this->actingAs($student)
                ->postJson(route('ai-chat.conversations.store'), ['section_id' => $section->id, 'message' => '質問'])
                ->assertForbidden();
        }
        $this->assertSame(1, AiChatConversation::query()->count());
        $this->assertSame([], $this->ai->calls);
    }

    public function test_context_enrollment_ignores_default_enrollment_not_learning(): void
    {
        $student = $this->learningStudent();
        $enrollment = $this->enrollAsDefault($student);
        $enrollment->update(['status' => 'failed']);

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), [])->assertCreated();

        $this->assertNull(AiChatConversation::query()->sole()->enrollment_id);
    }

    public function test_first_message_is_limited_to_2000_characters(): void
    {
        $student = $this->learningStudent();

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['message' => str_repeat('あ', 2001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message');
    }

    public function test_owner_can_rename_conversation_and_auto_title_stops(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create();

        $this->actingAs($student)->patch(route('ai-chat.conversations.update', $conversation), ['title' => '  探索アルゴリズムのまとめ  '])
            ->assertRedirect(route('ai-chat.conversations.show', $conversation))
            ->assertSessionHas('success', 'タイトルを変更しました。');

        $conversation->refresh();
        $this->assertSame('探索アルゴリズムのまとめ', $conversation->title);
        $this->assertNotNull($conversation->title_edited_at);
    }

    public function test_rename_validates_title(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create(['title' => '元のタイトル']);

        $this->actingAs($student)->from(route('ai-chat.conversations.show', $conversation))
            ->patch(route('ai-chat.conversations.update', $conversation), ['title' => ''])
            ->assertSessionHasErrors('title');
        $this->actingAs($student)
            ->patch(route('ai-chat.conversations.update', $conversation), ['title' => str_repeat('あ', 101)])
            ->assertSessionHasErrors('title');
        $this->actingAs($student)
            ->patch(route('ai-chat.conversations.update', $conversation), ['title' => str_repeat('あ', 100)])
            ->assertSessionHasNoErrors();

        $this->assertSame(str_repeat('あ', 100), $conversation->refresh()->title);
    }

    public function test_owner_can_delete_conversation_with_messages(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create();
        AiChatMessage::factory()->in($conversation)->fromStudent('質問')->create();
        AiChatMessage::factory()->in($conversation)->fromAssistant('回答')->create();
        $other = AiChatConversation::factory()->forStudent($student)->create();

        $this->actingAs($student)->delete(route('ai-chat.conversations.destroy', $conversation))
            ->assertRedirect(route('ai-chat.index'))
            ->assertSessionHas('success', '会話を削除しました。');

        $this->assertModelMissing($conversation);
        $this->assertModelExists($other);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    public function test_pages_show_error_page_when_api_key_is_not_configured(): void
    {
        $student = $this->learningStudent();
        $conversation = AiChatConversation::factory()->forStudent($student)->create();
        $this->ai->notConfigured();

        foreach ([route('ai-chat.index'), route('ai-chat.conversations.show', $conversation)] as $url) {
            $this->actingAs($student)->get($url)
                ->assertStatus(500)
                ->assertSee('AI 相談を利用できません')
                ->assertSee(AiChatNotConfiguredException::MESSAGE);
        }
        $this->actingAs($student)->post(route('ai-chat.conversations.store'), ['message' => '質問'])
            ->assertStatus(500)
            ->assertSee('AI 相談を利用できません');

        $this->assertSame(1, AiChatConversation::query()->count());
    }
}
