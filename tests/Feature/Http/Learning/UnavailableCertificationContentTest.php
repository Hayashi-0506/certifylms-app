<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Learning;

use App\Models\AiChatConversation;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\QuestionCategory;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\SectionQuestion;
use App\Models\SectionQuestionAnswer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AiChatTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 公開停止(アーカイブ・下書き戻し)になった資格と、学習中止になった資格の教材に、詳細画面以外からも触れられないことを検証する。
 */
class UnavailableCertificationContentTest extends TestCase
{
    use AiChatTestHelpers, ContentTestHelpers, RefreshDatabase;

    private User $student;

    private Certification $certification;

    private Enrollment $enrollment;

    private Section $section;

    private QuestionCategory $category;

    private SectionQuestion $question;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFakeAi();
        $this->student = $this->learningStudent();
        $this->certification = Certification::factory()->published()->create();
        $this->enrollment = Enrollment::factory()->for($this->student)->for($this->certification)->learning()->create();
        [, , $this->section] = $this->makePartChain($this->certification);
        $this->section->update(['title' => '対象の教材', 'body' => '計算量の説明']);
        $this->category = $this->makeCategory($this->certification);
        $this->question = SectionQuestion::factory()->forSection($this->section)->forCategory($this->category)
            ->published()->withOptions()->create();
    }

    public function test_enrollment_page_lists_contents_only_while_certification_is_published(): void
    {
        foreach (['contents', 'quizzes'] as $tab) {
            $url = route('learning.enrollments.show', ['enrollment' => $this->enrollment, 'tab' => $tab]);

            $this->certification->update(['status' => 'published']);
            $this->actingAs($this->student)->get($url)->assertOk()->assertSee('対象の教材');

            $this->certification->update(['status' => 'archived']);
            $this->actingAs($this->student)->get($url)
                ->assertOk()
                ->assertDontSee('対象の教材')
                ->assertSee('この資格は公開を停止しています');
        }
    }

    #[DataProvider('unavailableCertificationProvider')]
    public function test_search_returns_nothing_when_contents_are_unavailable(string $certificationStatus, string $enrollmentStatus): void
    {
        $url = route('contents.search', ['certification_id' => $this->certification->id, 'keyword' => '計算量']);
        $this->actingAs($this->student)->get($url)->assertOk()->assertSee('対象の教材');

        $this->makeUnavailable($certificationStatus, $enrollmentStatus);

        $this->actingAs($this->student)->get($url)
            ->assertOk()
            ->assertDontSee('対象の教材')
            ->assertDontSee('計算量の説明');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unavailableCertificationProvider(): array
    {
        return [
            '公開停止' => ['archived', 'learning'],
            '下書き' => ['draft', 'learning'],
            '合格済みでも公開停止なら不可' => ['archived', 'passed'],
            '学習中止' => ['published', 'failed'],
        ];
    }

    public function test_search_still_works_for_passed_enrollment(): void
    {
        $this->makeUnavailable('published', 'passed');

        $this->actingAs($this->student)
            ->get(route('contents.search', ['certification_id' => $this->certification->id, 'keyword' => '計算量']))
            ->assertOk()
            ->assertSee('対象の教材');
    }

    public function test_quiz_screens_are_not_found_when_certification_is_archived(): void
    {
        $answer = SectionQuestionAnswer::factory()->forUser($this->student)->forQuestion($this->question)->create();
        $drill = ['enrollment' => $this->enrollment, 'questionCategory' => $this->category];
        $urls = [
            route('quiz.sections.show', $this->section),
            route('quiz.sections.question', [$this->section, $this->question]),
            route('quiz.sections.result', [$this->section, $this->question, $answer]),
            route('quiz.drills.index', $this->enrollment),
            route('quiz.drills.category', $drill),
            route('quiz.drills.question', [...$drill, 'question' => $this->question]),
            route('quiz.drills.result', [...$drill, 'question' => $this->question, 'answer' => $answer]),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->student)->get($url)->assertOk();
        }

        $this->certification->update(['status' => 'archived']);

        foreach ($urls as $url) {
            $this->actingAs($this->student)->get($url)->assertNotFound();
        }
    }

    public function test_answer_is_rejected_when_certification_is_archived(): void
    {
        $this->certification->update(['status' => 'archived']);

        $this->actingAs($this->student)->from(route('dashboard.index'))
            ->post(route('quiz.answers.store', $this->question), [
                'selected_option_id' => $this->question->options()->first()->id,
                'source' => 'section_quiz',
                'section_id' => $this->section->id,
            ]);

        $this->assertDatabaseCount('section_question_answers', 0);
    }

    public function test_read_mark_cannot_be_changed_when_certification_is_archived(): void
    {
        $this->certification->update(['status' => 'archived']);

        $this->actingAs($this->student)->from(route('dashboard.index'))
            ->post(route('learning.sections.markRead', $this->section))
            ->assertRedirect(route('dashboard.index'))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('section_progresses', 0);

        SectionProgress::factory()->forEnrollment($this->enrollment)->forSection($this->section)->create();
        $this->actingAs($this->student)->from(route('dashboard.index'))
            ->delete(route('learning.sections.unmarkRead', $this->section))
            ->assertRedirect(route('dashboard.index'))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('section_progresses', 1);
    }

    public function test_ai_chat_cannot_be_started_from_archived_contents(): void
    {
        $this->actingAs($this->student)
            ->postJson(route('ai-chat.conversations.store'), ['section_id' => $this->section->id])
            ->assertSuccessful();
        AiChatConversation::query()->delete();

        $this->certification->update(['status' => 'archived']);

        $this->actingAs($this->student)
            ->postJson(route('ai-chat.conversations.store'), ['section_id' => $this->section->id])
            ->assertNotFound();
        $this->assertDatabaseCount('ai_chat_conversations', 0);
    }

    public function test_learning_session_starts_only_when_section_is_displayed(): void
    {
        $url = route('learning.sections.show', $this->section);

        $this->certification->update(['status' => 'archived']);
        $this->actingAs($this->student)->get($url)->assertNotFound();
        $this->certification->update(['status' => 'published']);
        $this->enrollment->update(['status' => 'failed']);
        $this->actingAs($this->student)->get($url)->assertForbidden();
        $this->assertSame(0, LearningSession::query()->count());

        $this->enrollment->update(['status' => 'learning']);
        $this->actingAs($this->student)->get($url)->assertOk();
        $this->assertSame(1, LearningSession::query()->count());
    }

    private function makeUnavailable(string $certificationStatus, string $enrollmentStatus): void
    {
        $this->certification->update(['status' => $certificationStatus]);
        $this->enrollment->update(['status' => $enrollmentStatus]);
    }
}
