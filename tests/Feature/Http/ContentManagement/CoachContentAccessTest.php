<?php

declare(strict_types=1);

namespace Tests\Feature\Http\ContentManagement;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Part;
use App\Models\SectionImage;
use App\Models\SectionQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * コーチによる教材管理(Part / Chapter / Section / 教材内画像 / 演習問題 / 出題分野マスタ)の認可を、
 * 全ルートについて HTTP 経由で検証する。担当資格は操作が完了し、担当外資格は 403 になる。
 */
class CoachContentAccessTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function screenProvider(): array
    {
        return [
            'Part 一覧' => ['admin.certifications.parts.index', 'certification'],
            'Part 詳細' => ['admin.parts.show', 'part'],
            'Chapter 詳細' => ['admin.chapters.show', 'chapter'],
            'Section 編集' => ['admin.sections.show', 'section'],
            '演習問題 一覧' => ['admin.sections.questions.index', 'section'],
            '演習問題 作成' => ['admin.sections.questions.create', 'section'],
            '演習問題 詳細' => ['admin.section-questions.show', 'question'],
            '出題分野マスタ 一覧' => ['admin.certifications.question-categories.index', 'certification'],
        ];
    }

    /**
     * 5 番目の要素は操作前の公開状態、6 番目は成功時の Flash メッセージ。
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public static function operationProvider(): array
    {
        return [
            'Part 作成' => ['post', 'admin.certifications.parts.store', 'certification', 'title', 'draft', 'Partを作成しました。'],
            'Part 更新' => ['patch', 'admin.parts.update', 'part', 'title', 'draft', 'Partを更新しました。'],
            'Part 削除' => ['delete', 'admin.parts.destroy', 'emptyPart', 'none', 'draft', 'Partを削除しました。'],
            'Part 公開' => ['post', 'admin.parts.publish', 'part', 'none', 'draft', 'Partを公開しました。'],
            'Part 非公開' => ['post', 'admin.parts.unpublish', 'part', 'none', 'published', 'Partを下書きに戻しました。'],
            'Part 並び替え' => ['patch', 'admin.certifications.parts.reorder', 'certification', 'part-ids', 'draft', '並び順を更新しました。'],
            'Chapter 作成' => ['post', 'admin.parts.chapters.store', 'part', 'title', 'draft', 'Chapterを作成しました。'],
            'Chapter 更新' => ['patch', 'admin.chapters.update', 'chapter', 'title', 'draft', 'Chapterを更新しました。'],
            'Chapter 削除' => ['delete', 'admin.chapters.destroy', 'emptyChapter', 'none', 'draft', 'Chapterを削除しました。'],
            'Chapter 公開' => ['post', 'admin.chapters.publish', 'chapter', 'none', 'draft', 'Chapterを公開しました。'],
            'Chapter 非公開' => ['post', 'admin.chapters.unpublish', 'chapter', 'none', 'published', 'Chapterを下書きに戻しました。'],
            'Chapter 並び替え' => ['patch', 'admin.parts.chapters.reorder', 'part', 'chapter-ids', 'draft', '並び順を更新しました。'],
            'Section 作成' => ['post', 'admin.chapters.sections.store', 'chapter', 'section', 'draft', 'Sectionを作成しました。'],
            'Section 更新' => ['patch', 'admin.sections.update', 'section', 'section', 'draft', 'Sectionを更新しました。'],
            'Section 削除' => ['delete', 'admin.sections.destroy', 'section', 'none', 'draft', 'Sectionを削除しました。'],
            'Section 公開' => ['post', 'admin.sections.publish', 'section', 'none', 'draft', 'Sectionを公開しました。'],
            'Section 非公開' => ['post', 'admin.sections.unpublish', 'section', 'none', 'published', 'Sectionを下書きに戻しました。'],
            'Section 並び替え' => ['patch', 'admin.chapters.sections.reorder', 'chapter', 'section-ids', 'draft', '並び順を更新しました。'],
            '演習問題 作成' => ['post', 'admin.sections.questions.store', 'section', 'question', 'draft', '演習問題を作成しました。'],
            '演習問題 更新' => ['patch', 'admin.section-questions.update', 'question', 'question', 'draft', '演習問題を更新しました。'],
            '演習問題 削除' => ['delete', 'admin.section-questions.destroy', 'question', 'none', 'draft', '演習問題を削除しました。'],
            '演習問題 公開' => ['post', 'admin.section-questions.publish', 'question', 'none', 'draft', '演習問題を公開しました。'],
            '演習問題 非公開' => ['post', 'admin.section-questions.unpublish', 'question', 'none', 'published', '演習問題を下書きに戻しました。'],
            '出題分野マスタ 作成' => ['post', 'admin.certifications.question-categories.store', 'certification', 'category', 'draft', '出題分野を作成しました。'],
            '出題分野マスタ 更新' => ['patch', 'admin.question-categories.update', 'unusedCategory', 'category', 'draft', '出題分野を更新しました。'],
            '出題分野マスタ 削除' => ['delete', 'admin.question-categories.destroy', 'unusedCategory', 'none', 'draft', '出題分野を削除しました。'],
        ];
    }

    #[DataProvider('screenProvider')]
    public function test_assigned_coach_can_open_screen(string $routeName, string $target): void
    {
        [$coach, $content] = $this->arrangeContent(assigned: true);

        $this->actingAs($coach)
            ->get(route($routeName, $content[$target]))
            ->assertOk();
    }

    #[DataProvider('screenProvider')]
    public function test_non_assigned_coach_cannot_open_screen(string $routeName, string $target): void
    {
        [$coach, $content] = $this->arrangeContent(assigned: false);

        $this->actingAs($coach)
            ->get(route($routeName, $content[$target]))
            ->assertForbidden();
    }

    #[DataProvider('operationProvider')]
    public function test_assigned_coach_can_operate(
        string $method,
        string $routeName,
        string $target,
        string $payload,
        string $status,
        string $message,
    ): void {
        [$coach, $content] = $this->arrangeContent(assigned: true, status: $status);

        $this->operate($coach, $method, $routeName, $content[$target], $this->payload($payload, $content))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', $message);
    }

    #[DataProvider('operationProvider')]
    public function test_non_assigned_coach_cannot_operate(
        string $method,
        string $routeName,
        string $target,
        string $payload,
        string $status,
        string $message,
    ): void {
        [$coach, $content] = $this->arrangeContent(assigned: false, status: $status);

        $this->operate($coach, $method, $routeName, $content[$target], $this->payload($payload, $content))
            ->assertForbidden()
            ->assertSessionMissing('success');
    }

    public function test_assigned_coach_can_preview_and_manage_section_images(): void
    {
        Storage::fake('public');
        [$coach, $content] = $this->arrangeContent(assigned: true);

        $this->actingAs($coach)
            ->postJson(route('admin.sections.preview', $content['section']), ['body' => '# 見出し'])
            ->assertOk()
            ->assertJsonStructure(['html']);

        $imageId = $this->postJson(route('admin.sections.images.store', $content['section']), [
            'file' => UploadedFile::fake()->image('cover.png', 100, 100),
        ])->assertCreated()->json('id');

        $this->deleteJson(route('admin.section-images.destroy', $imageId))->assertNoContent();
    }

    public function test_non_assigned_coach_cannot_preview_or_manage_section_images(): void
    {
        Storage::fake('public');
        [$coach, $content] = $this->arrangeContent(assigned: false);
        $image = SectionImage::factory()->for($content['section'])->create();

        $this->actingAs($coach)
            ->postJson(route('admin.sections.preview', $content['section']), ['body' => '# 見出し'])
            ->assertForbidden();
        $this->postJson(route('admin.sections.images.store', $content['section']), [
            'file' => UploadedFile::fake()->image('cover.png', 100, 100),
        ])->assertForbidden();
        $this->deleteJson(route('admin.section-images.destroy', $image))->assertForbidden();

        $this->assertSame(1, SectionImage::query()->count());
    }

    public function test_coach_loses_access_after_unassigned(): void
    {
        [$coach, $content] = $this->arrangeContent(assigned: true);
        $content['certification']->coaches()->updateExistingPivot($coach->id, ['unassigned_at' => now()]);

        $this->actingAs($coach)
            ->get(route('admin.certifications.parts.index', $content['certification']))
            ->assertForbidden();
        $this->patch(route('admin.parts.update', $content['part']), ['title' => '更新後'])
            ->assertForbidden();
    }

    /**
     * 操作対象の教材一式と、別資格を担当するコーチを用意する。$assigned が true なら対象の資格も担当させる。
     *
     * @return array{0: User, 1: array<string, mixed>}
     */
    private function arrangeContent(bool $assigned, string $status = 'draft'): array
    {
        $coach = User::factory()->coach()->create();
        $this->assignCoach($coach, Certification::factory()->published()->create());

        $certification = Certification::factory()->published()->create();
        if ($assigned) {
            $this->assignCoach($coach, $certification);
        }

        [$part, $chapter, $section] = $this->makePartChain($certification, $status);
        $category = $this->makeCategory($certification);
        $question = SectionQuestion::factory()
            ->forSection($section)
            ->forCategory($category)
            ->withOptions(2)
            ->create(['status' => $status]);

        return [$coach, [
            'certification' => $certification,
            'part' => $part,
            'chapter' => $chapter,
            'section' => $section,
            'question' => $question,
            'category' => $category,
            // 子要素が残る Part / Chapter は外部キー制約で削除できないため、削除の検証には子を持たないものを使う
            'emptyPart' => Part::factory()->forCertification($certification)->draft()->create(),
            'emptyChapter' => Chapter::factory()->forPart($part)->draft()->create(),
            'unusedCategory' => $this->makeCategory($certification),
        ]];
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private function payload(string $type, array $content): array
    {
        return match ($type) {
            'title' => ['title' => 'コーチが入力したタイトル'],
            'section' => ['title' => 'コーチが入力したタイトル', 'body' => '# 本文'],
            'part-ids' => ['ids' => [$content['emptyPart']->id, $content['part']->id]],
            'chapter-ids' => ['ids' => [$content['emptyChapter']->id, $content['chapter']->id]],
            'section-ids' => ['ids' => [$content['section']->id]],
            'category' => ['name' => '新しい分野', 'slug' => 'coach-category', 'sort_order' => 10],
            'question' => [
                'body' => 'コーチが入力した問題文',
                'category_id' => $content['category']->id,
                'options' => [
                    ['body' => '正答', 'is_correct' => true, 'order' => 0],
                    ['body' => '誤答', 'is_correct' => false, 'order' => 1],
                ],
            ],
            'none' => [],
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function operate(User $coach, string $method, string $routeName, mixed $target, array $payload): TestResponse
    {
        return $this->actingAs($coach)->{$method}(route($routeName, $target), $payload);
    }
}
