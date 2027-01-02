<?php

declare(strict_types=1);

namespace Tests\Feature\Http\ContentManagement;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 教材管理の階層一覧(Part / Chapter / Section)で、並び替えの結果が画面の表示順に反映されることの検証。
 * 画面のドラッグ操作(reorder.js)のための、スクリプトの読み込みと JSON 応答もここで検証する。
 * 登録順は A → B → C とし、担当コーチが C → A → B に並び替える。
 */
class ContentListOrderTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    private User $coach;

    private Certification $certification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->coach()->create();
        $this->certification = Certification::factory()->published()->create();
        $this->assignCoach($this->coach, $this->certification);
    }

    public function test_reordered_parts_are_displayed_in_new_order(): void
    {
        $a = Part::factory()->forCertification($this->certification)->create(['title' => '教材A', 'order' => 1]);
        $b = Part::factory()->forCertification($this->certification)->create(['title' => '教材B', 'order' => 2]);
        $c = Part::factory()->forCertification($this->certification)->create(['title' => '教材C', 'order' => 3]);

        $this->actingAs($this->coach)
            ->patch(route('admin.certifications.parts.reorder', $this->certification), [
                'ids' => [$c->id, $a->id, $b->id],
            ])
            ->assertRedirect();

        $this->actingAs($this->coach)
            ->get(route('admin.certifications.parts.index', $this->certification))
            ->assertOk()
            ->assertSeeInOrder(['教材C', '教材A', '教材B']);
    }

    public function test_reordered_chapters_are_displayed_in_new_order(): void
    {
        $part = Part::factory()->forCertification($this->certification)->create();
        $a = Chapter::factory()->forPart($part)->create(['title' => '教材A', 'order' => 1]);
        $b = Chapter::factory()->forPart($part)->create(['title' => '教材B', 'order' => 2]);
        $c = Chapter::factory()->forPart($part)->create(['title' => '教材C', 'order' => 3]);

        $this->actingAs($this->coach)
            ->patch(route('admin.parts.chapters.reorder', $part), [
                'ids' => [$c->id, $a->id, $b->id],
            ])
            ->assertRedirect();

        $this->actingAs($this->coach)
            ->get(route('admin.parts.show', $part))
            ->assertOk()
            ->assertSeeInOrder(['教材C', '教材A', '教材B']);
    }

    public function test_reordered_sections_are_displayed_in_new_order(): void
    {
        $part = Part::factory()->forCertification($this->certification)->create();
        $chapter = Chapter::factory()->forPart($part)->create();
        $a = Section::factory()->forChapter($chapter)->create(['title' => '教材A', 'order' => 1]);
        $b = Section::factory()->forChapter($chapter)->create(['title' => '教材B', 'order' => 2]);
        $c = Section::factory()->forChapter($chapter)->create(['title' => '教材C', 'order' => 3]);

        $this->actingAs($this->coach)
            ->patch(route('admin.chapters.sections.reorder', $chapter), [
                'ids' => [$c->id, $a->id, $b->id],
            ])
            ->assertRedirect();

        $this->actingAs($this->coach)
            ->get(route('admin.chapters.show', $chapter))
            ->assertOk()
            ->assertSeeInOrder(['教材C', '教材A', '教材B']);
    }

    public function test_reorder_returns_json_for_drag_operation(): void
    {
        $part = Part::factory()->forCertification($this->certification)->create(['order' => 1]);
        $chapter = Chapter::factory()->forPart($part)->create(['order' => 1]);
        $section = Section::factory()->forChapter($chapter)->create(['order' => 1]);

        $requests = [
            [route('admin.certifications.parts.reorder', $this->certification), $part->id],
            [route('admin.parts.chapters.reorder', $part), $chapter->id],
            [route('admin.chapters.sections.reorder', $chapter), $section->id],
        ];

        foreach ($requests as [$url, $id]) {
            $this->actingAs($this->coach)
                ->patchJson($url, ['ids' => [$id]])
                ->assertOk()
                ->assertExactJson(['message' => '並び順を更新しました。']);
        }
    }

    public function test_list_screens_load_reorder_script(): void
    {
        $part = Part::factory()->forCertification($this->certification)->create();
        $chapter = Chapter::factory()->forPart($part)->create();
        Section::factory()->forChapter($chapter)->create();

        $loaded = [];
        $this->mock(Vite::class)
            ->shouldReceive('__invoke')
            ->andReturnUsing(function (string|array $entrypoints) use (&$loaded): string {
                array_push($loaded, ...(array) $entrypoints);

                return '';
            });

        $urls = [
            route('admin.certifications.parts.index', $this->certification),
            route('admin.parts.show', $part),
            route('admin.chapters.show', $chapter),
        ];

        foreach ($urls as $url) {
            $loaded = [];
            $this->actingAs($this->coach)->get($url)->assertOk();
            $this->assertContains('resources/js/content-management/reorder.js', $loaded, $url);
        }
    }
}
