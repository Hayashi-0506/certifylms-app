<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Enrollment;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * コーチの受講登録管理一覧(enrollments.index)の表示範囲を検証する HTTP 統合テスト。
 * 担当資格に属する受講登録だけが、絞り込みの有無にかかわらず表示されることを保証する。
 */
class CoachIndexTest extends TestCase
{
    use ContentTestHelpers;
    use RefreshDatabase;

    private User $coach;

    private Certification $assignedCertification;

    private Enrollment $assigned;

    private Enrollment $unassigned;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->coach()->inProgress()->create();

        $this->assignedCertification = Certification::factory()->published()->create(['name' => '担当している資格']);
        $this->assignCoach($this->coach, $this->assignedCertification);

        // 担当外の資格には別のコーチを割り当て、「コーチがいる資格」ではなく「自分が担当する資格」で絞ることを確認する
        $otherCertification = Certification::factory()->published()->create(['name' => '担当していない資格']);
        $this->assignCoach(User::factory()->coach()->inProgress()->create(), $otherCertification);

        $this->assigned = Enrollment::factory()
            ->for(User::factory()->student()->inProgress()->create(['name' => '検索太郎 担当']))
            ->for($this->assignedCertification)
            ->learning()
            ->create();
        $this->unassigned = Enrollment::factory()
            ->for(User::factory()->student()->inProgress()->create(['name' => '検索花子 担当外']))
            ->for($otherCertification)
            ->learning()
            ->create();
    }

    public function test_coach_sees_only_enrollments_of_assigned_certifications(): void
    {
        $response = $this->actingAs($this->coach)->get(route('enrollments.index'));

        $response->assertOk();
        $this->assertSame([$this->assigned->id], $response->viewData('enrollments')->pluck('id')->all());
        $this->assertSame(1, $response->viewData('enrollments')->total(), '件数にも担当外を含めないはず');
        $response->assertSee('検索太郎 担当');
        $response->assertDontSee('検索花子 担当外');
        $response->assertDontSee('担当していない資格');
    }

    public function test_keyword_and_status_filters_do_not_reveal_unassigned_enrollments(): void
    {
        $response = $this->actingAs($this->coach)->get(route('enrollments.index', [
            'keyword' => '検索',
            'status' => 'learning',
        ]));

        $response->assertOk();
        $this->assertSame([$this->assigned->id], $response->viewData('enrollments')->pluck('id')->all());
    }

    public function test_specifying_unassigned_certification_returns_no_rows(): void
    {
        $response = $this->actingAs($this->coach)->get(route('enrollments.index', [
            'certification_id' => $this->unassigned->certification_id,
        ]));

        $response->assertOk();
        $this->assertCount(0, $response->viewData('enrollments'), 'URL で担当外の資格を指定しても表示しないはず');
    }

    public function test_coach_released_from_assignment_no_longer_sees_enrollments(): void
    {
        CertificationCoachAssignment::query()
            ->where('user_id', $this->coach->id)
            ->where('certification_id', $this->assignedCertification->id)
            ->update(['unassigned_at' => now()]);

        $response = $this->actingAs($this->coach)->get(route('enrollments.index'));

        $response->assertOk();
        $this->assertCount(0, $response->viewData('enrollments'), '担当を外れた資格の受講登録は表示しないはず');
    }

    public function test_admin_still_sees_all_enrollments(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();

        $response = $this->actingAs($admin)->get(route('enrollments.index'));

        $response->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->assigned->id, $this->unassigned->id],
            $response->viewData('enrollments')->pluck('id')->all(),
        );
    }
}
