<?php

declare(strict_types=1);

namespace Tests\Feature\Http\WeakDrill;

use App\Enums\ContentStatus;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\QuestionCategory;
use App\Models\Section;
use App\Models\SectionQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShowQuestionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{?string}>
     */
    public static function draftTargets(): array
    {
        return ['すべて公開' => [null], '問題が下書き' => ['question'], 'Section が下書き' => ['section'], 'Part が下書き' => ['part']];
    }

    #[DataProvider('draftTargets')]
    public function test_draft_question_is_not_shown_by_direct_url(?string $draft): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $category = QuestionCategory::factory()->for($certification)->create();
        $part = Part::factory()->for($certification)->published()->create();
        $chapter = Chapter::factory()->for($part)->published()->create();
        $section = Section::factory()->for($chapter)->published()->create();
        $question = SectionQuestion::factory()->for($section)->for($category, 'category')->published()
            ->create(['body' => '問題文そのもの']);

        if ($draft !== null) {
            compact('question', 'section', 'part')[$draft]->update(['status' => ContentStatus::Draft]);
        }

        $response = $this->actingAs($student)->get(route('quiz.drills.question', [$enrollment, $category, $question]));

        $draft === null
            ? $response->assertOk()->assertSee('問題文そのもの')
            : $response->assertRedirect()->assertSessionHas('error');
    }
}
