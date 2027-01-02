<?php

declare(strict_types=1);

namespace Tests\Feature\Http\ContentManagement;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionImage;
use App\Models\SectionProgress;
use App\Models\SectionQuestion;
use App\Models\SectionQuestionAnswer;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 配下のデータや受講生の記録が残っている教材を削除すると、500 ではなく元の画面へ戻して理由を出すことを検証する。
 */
class ContentDeletionTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    private Part $part;

    private Chapter $chapter;

    private Section $section;

    private SectionQuestion $question;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $certification = Certification::factory()->published()->create();
        $this->part = Part::factory()->forCertification($certification)->draft()->create();
        $this->chapter = Chapter::factory()->forPart($this->part)->draft()->create();
        $this->section = Section::factory()->forChapter($this->chapter)->draft()->create();
        $this->enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $this->question = SectionQuestion::factory()->forSection($this->section)
            ->forCategory($this->makeCategory($certification))->draft()->withOptions()->create();
    }

    #[DataProvider('blockedProvider')]
    public function test_content_with_remaining_data_cannot_be_deleted(string $target, ?string $remaining, string $route, string $message): void
    {
        match ($remaining) {
            'image' => SectionImage::factory()->forSection($this->section)->create(),
            'session' => LearningSession::factory()->forEnrollment($this->enrollment)->forSection($this->section)->closed()->create(),
            'progress' => SectionProgress::factory()->forEnrollment($this->enrollment)->forSection($this->section)->create(),
            'answer' => SectionQuestionAnswer::factory()->forUser($this->enrollment->user)->forQuestion($this->question)->create(),
            null => null,
        };

        $this->destroyContent($route, $this->{$target})
            ->assertRedirect(route('dashboard.index'))
            ->assertSessionHas('error', $message);

        $this->assertModelExists($this->{$target});
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string, 3: string}>
     */
    public static function blockedProvider(): array
    {
        $records = '受講生の学習記録がある%sは削除できません。';

        return [
            'Chapter がある Part' => ['part', null, 'admin.parts.destroy', 'Chapterが残っているPartは削除できません。先にChapterを削除してください。'],
            'Section がある Chapter' => ['chapter', null, 'admin.chapters.destroy', 'Sectionが残っているChapterは削除できません。先にSectionを削除してください。'],
            '画像がある Section' => ['section', 'image', 'admin.sections.destroy', '画像が残っているSectionは削除できません。先に画像を削除してください。'],
            '学習時間の記録がある Section' => ['section', 'session', 'admin.sections.destroy', sprintf($records, 'Section')],
            '読了の記録がある Section' => ['section', 'progress', 'admin.sections.destroy', sprintf($records, 'Section')],
            '解答がある問題を含む Section' => ['section', 'answer', 'admin.sections.destroy', sprintf($records, 'Section')],
            '解答がある演習問題' => ['question', 'answer', 'admin.section-questions.destroy', sprintf($records, '演習問題')],
        ];
    }

    public function test_contents_can_be_deleted_from_the_bottom_up(): void
    {
        $this->destroyContent('admin.sections.destroy', $this->section)->assertSessionHas('success');
        $this->destroyContent('admin.chapters.destroy', $this->chapter)->assertSessionHas('success');
        $this->destroyContent('admin.parts.destroy', $this->part)->assertSessionHas('success');

        $this->assertModelMissing($this->question);
        $this->assertModelMissing($this->section);
        $this->assertModelMissing($this->chapter);
        $this->assertModelMissing($this->part);
    }

    private function destroyContent(string $route, Model $content): TestResponse
    {
        return $this->actingAs(User::factory()->admin()->create())
            ->from(route('dashboard.index'))
            ->delete(route($route, $content));
    }
}
