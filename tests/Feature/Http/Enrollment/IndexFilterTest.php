<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Enrollment;

use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 受講登録一覧の絞り込みに不正な値を渡しても 500 にならず、入力エラーとして扱うことを検証する。
 */
class IndexFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_filters_are_validation_errors(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        foreach ([$admin, $coach] as $staff) {
            $this->actingAs($staff)->from(route('dashboard.index'))
                ->get(route('enrollments.index', ['status' => 'xxx', 'certification_id' => 'xxx', 'keyword' => str_repeat('あ', 101)]))
                ->assertRedirect(route('dashboard.index'))
                ->assertSessionHasErrors([
                    'status' => '選択された ステータス は無効です。',
                    'certification_id',
                    'keyword',
                ]);
        }
    }

    public function test_valid_and_empty_filters_work(): void
    {
        $admin = User::factory()->admin()->create();
        $learning = Enrollment::factory()->learning()->create();
        $failed = Enrollment::factory()->failed()->create();
        $deleted = Enrollment::factory()->learning()->create();
        $deleted->delete();

        $ids = fn (array $query): array => $this->actingAs($admin)->get(route('enrollments.index', $query))
            ->assertOk()->viewData('enrollments')->pluck('id')->sort()->values()->all();
        $sorted = fn (Enrollment ...$enrollments): array => collect($enrollments)->pluck('id')->sort()->values()->all();

        $this->assertSame($sorted($learning), $ids(['status' => 'learning']));
        $this->assertSame($sorted($learning, $failed), $ids(['status' => '', 'certification_id' => '', 'keyword' => '']));
        $this->assertSame($sorted($failed), $ids(['certification_id' => $failed->certification_id]));
        $this->assertSame($sorted($learning, $deleted), $ids(['status' => 'learning', 'with_trashed' => '1']));
    }
}
