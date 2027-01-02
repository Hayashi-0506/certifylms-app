<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MockExam;

use App\Models\Certification;
use App\Models\MockExam;
use App\Models\MockExamQuestion;
use App\Models\User;
use App\UseCases\MockExam\IndexAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 模試マスタ一覧の取得 Action の Feature テスト。
 * 各行の関連情報が一括取得されること、取得方法を変えても並びと表示内容が保たれることを検証する。
 */
class IndexActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_related_data_is_available_without_additional_queries(): void
    {
        $admin = User::factory()->admin()->create();
        $creator = User::factory()->coach()->create(['name' => '作成 太郎']);
        $updater = User::factory()->coach()->create(['name' => '更新 花子']);
        $certification = Certification::factory()->published()->create(['name' => '計測用資格']);
        $withQuestions = MockExam::factory()->forCertification($certification)->create([
            'order' => 1,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
        ]);
        MockExamQuestion::factory()->count(3)->forMockExam($withQuestions)->create();
        MockExam::factory()->forCertification($certification)->create(['order' => 2]);

        $mockExams = app(IndexAction::class)($admin);

        DB::enableQueryLog();
        $first = $mockExams->items()[0];
        $this->assertSame('計測用資格', $first->certification->name);
        $this->assertSame('作成 太郎', $first->createdBy->name);
        $this->assertSame('更新 花子', $first->updatedBy->name);
        $this->assertSame(
            [3, 0],
            array_map(fn (MockExam $mockExam) => $mockExam->mock_exam_questions_count, $mockExams->items()),
        );
        $this->assertSame([], DB::getQueryLog(), '各行の関連情報を参照したときに追加のクエリが走っている');
    }

    public function test_order_is_certification_then_order_then_latest_update(): void
    {
        $admin = User::factory()->admin()->create();
        [$certA, $certB] = Certification::factory()->published()->count(2)->create()->sortBy('id')->values()->all();
        $now = now()->startOfSecond();

        $last = MockExam::factory()->forCertification($certB)->create(['order' => 0]);
        $third = MockExam::factory()->forCertification($certA)->create(['order' => 2]);
        $second = MockExam::factory()->forCertification($certA)->create(['order' => 1, 'updated_at' => $now->copy()->subDay()]);
        $first = MockExam::factory()->forCertification($certA)->create(['order' => 1, 'updated_at' => $now]);

        $mockExams = app(IndexAction::class)($admin);

        $this->assertSame(
            [$first->id, $second->id, $third->id, $last->id],
            array_column($mockExams->items(), 'id'),
        );
    }

    public function test_index_screen_shows_dash_when_updater_is_withdrawn(): void
    {
        $admin = User::factory()->admin()->create();
        $updater = User::factory()->coach()->create(['name' => '退会 次郎']);
        MockExam::factory()->create(['updated_by_user_id' => $updater->id]);
        $updater->delete();

        $this->actingAs($admin)
            ->get(route('admin.mock-exams.index'))
            ->assertOk()
            ->assertSee('<span class="text-xs text-ink-500">—</span>', false)
            ->assertDontSee('退会 次郎');
    }
}
