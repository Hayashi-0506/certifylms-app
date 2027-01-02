<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use App\UseCases\Enrollment\DestroyAction;
use App\UseCases\Enrollment\FailAction;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use App\UseCases\Enrollment\ResumeAction;
use App\UseCases\Enrollment\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * 管理者ダッシュボードの集計キャッシュが、受講登録の件数を変えるすべての業務操作で無効化されることと、
 * 無効化のタイミング(コミット後)・保存時間の設定を検証する。
 */
class AdminDashboardCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_enrollment_refreshes_dashboard(): void
    {
        $certification = Certification::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->create();
        $this->assertDashboard(learning: 0, passed: 0, failed: 0);

        app(StoreAction::class)($student, ['certification_id' => $certification->id]);

        $this->assertDashboard(learning: 1, passed: 0, failed: 0);
    }

    public function test_receiving_certificate_refreshes_dashboard(): void
    {
        Storage::fake('private');
        $enrollment = Enrollment::factory()->learning()->create();
        $mockExam = MockExam::factory()->for($enrollment->certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($mockExam)->create(['pass' => true]);
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        app(ReceiveCertificateAction::class)($enrollment);

        $this->assertDashboard(learning: 0, passed: 1, failed: 0);
    }

    public function test_failing_by_admin_refreshes_dashboard(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $admin = User::factory()->admin()->inProgress()->create();
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        app(FailAction::class)($enrollment, $admin, null);

        $this->assertDashboard(learning: 0, passed: 0, failed: 1);
    }

    public function test_resuming_refreshes_dashboard(): void
    {
        $enrollment = Enrollment::factory()->failed()->create();
        $this->assertDashboard(learning: 0, passed: 0, failed: 1);

        app(ResumeAction::class)($enrollment, $enrollment->user);

        $this->assertDashboard(learning: 1, passed: 0, failed: 0);
    }

    public function test_cancelling_enrollment_refreshes_dashboard(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        app(DestroyAction::class)($enrollment);

        $this->assertDashboard(learning: 0, passed: 0, failed: 0);
    }

    public function test_scheduled_expiration_refreshes_dashboard(): void
    {
        Enrollment::factory()->learning()->create(['exam_date' => now()->subDay()]);
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        $this->artisan('enrollments:fail-expired')->assertSuccessful();

        $this->assertDashboard(learning: 0, passed: 0, failed: 1);
    }

    public function test_cache_is_kept_until_the_transaction_commits(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        DB::transaction(function () use ($enrollment): void {
            $this->transitionToFailed($enrollment);

            $this->assertTrue(Cache::has(config('dashboard.admin_kpi_cache_key')));
            $this->assertTrue(Cache::has(config('dashboard.admin_completion_rate_cache_key')));
        });

        $this->assertFalse(Cache::has(config('dashboard.admin_kpi_cache_key')));
        $this->assertFalse(Cache::has(config('dashboard.admin_completion_rate_cache_key')));
    }

    public function test_cache_is_kept_when_the_transaction_rolls_back(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);

        try {
            DB::transaction(function () use ($enrollment): void {
                $this->transitionToFailed($enrollment);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertTrue(Cache::has(config('dashboard.admin_kpi_cache_key')));
        $this->assertTrue(Cache::has(config('dashboard.admin_completion_rate_cache_key')));
        $this->assertDashboard(learning: 1, passed: 0, failed: 0);
    }

    public function test_changes_without_transition_are_reflected_after_configured_ttl(): void
    {
        config(['dashboard.admin_cache_ttl' => 60]);
        $certification = Certification::factory()->published()->create(['name' => '変更前']);
        Enrollment::factory()->for($certification)->learning()->create();
        $this->freezeSecond();
        $this->assertSame('変更前', $this->firstCertificationName());

        $certification->update(['name' => '変更後']);

        $this->travel(59)->seconds();
        $this->assertSame('変更前', $this->firstCertificationName());

        $this->travel(1)->seconds();
        $this->assertSame('変更後', $this->firstCertificationName());
    }

    public function test_zero_ttl_disables_cache(): void
    {
        config(['dashboard.admin_cache_ttl' => 0]);
        $this->assertDashboard(learning: 0, passed: 0, failed: 0);

        Enrollment::factory()->learning()->create();

        $this->assertDashboard(learning: 1, passed: 0, failed: 0);
    }

    /**
     * ダッシュボードを開き(= 集計をキャッシュさせ)、全体 KPI と資格別修了率の両方が期待どおりか確認する。
     */
    private function assertDashboard(int $learning, int $passed, int $failed): void
    {
        $dashboard = app(FetchAdminDashboardAction::class)(User::factory()->admin()->make());

        $this->assertSame(
            [$learning, $passed, $failed],
            [$dashboard->kpi['learning_count'], $dashboard->kpi['passed_count'], $dashboard->kpi['failed_count']],
            '全体 KPI が最新の件数と一致しません',
        );
        $this->assertSame(
            [$learning, $passed, $failed],
            [
                $dashboard->completionRateByCertification->sum('learning'),
                $dashboard->completionRateByCertification->sum('passed'),
                $dashboard->completionRateByCertification->sum('failed'),
            ],
            '資格別修了率が最新の件数と一致しません',
        );
    }

    private function firstCertificationName(): string
    {
        $dashboard = app(FetchAdminDashboardAction::class)(User::factory()->admin()->make());

        return $dashboard->completionRateByCertification->first()['certification_name'];
    }

    private function transitionToFailed(Enrollment $enrollment): void
    {
        $enrollment->update(['status' => EnrollmentStatus::Failed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $enrollment,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Failed,
            null,
        );
    }
}
