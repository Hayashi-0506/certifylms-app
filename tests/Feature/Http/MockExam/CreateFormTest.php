<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MockExam;

use App\Models\Certification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 模試の作成画面・一覧画面・受験結果一覧画面で選べる資格の範囲と、合格点の案内文を検証する。
 */
class CreateFormTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    public function test_coach_can_choose_only_assigned_certifications(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $assigned = Certification::factory()->published()->create();
        $other = Certification::factory()->published()->create();
        $this->assignCoach($coach, $assigned);

        foreach (['admin.mock-exams.create', 'admin.mock-exams.index', 'admin.mock-exam-sessions.index'] as $route) {
            $certifications = $this->actingAs($coach)->get(route($route))->assertOk()->viewData('certifications');
            $this->assertSame([$assigned->id], $certifications->modelKeys());

            $certifications = $this->actingAs(User::factory()->admin()->create())->get(route($route))->viewData('certifications');
            $this->assertEqualsCanonicalizing([$assigned->id, $other->id], $certifications->modelKeys());
        }
    }

    public function test_passing_score_hint_says_or_more(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.mock-exams.create'))
            ->assertSee('受講生の得点率がこの値以上で合格')
            ->assertDontSee('超えると合格');
    }
}
