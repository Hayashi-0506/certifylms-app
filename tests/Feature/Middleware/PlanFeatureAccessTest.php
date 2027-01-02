<?php

declare(strict_types=1);

namespace Tests\Feature\Middleware;

use App\Enums\MeetingStatus;
use App\Http\Middleware\EnsureActiveLearning;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CertificateTestHelpers;
use Tests\TestCase;

/**
 * 卒業(graduated)した受講生が、実際のルートでプラン機能を使えず、卒業後も使える機能だけを使えることの検証。
 *
 * Middleware 単体の判定は EnsureActiveLearningTest、ここではルートへの適用漏れを確認する。
 */
class PlanFeatureAccessTest extends TestCase
{
    use CertificateTestHelpers;
    use RefreshDatabase;

    /**
     * 受講生がアクセスでき、active-learning を掛けないルート(= 卒業後も使える)。
     *
     * 受講生向けのルートを追加してこのテストが失敗したら、プラン機能なら active-learning を掛け、
     * 卒業後も使わせる機能ならここに追加する。
     */
    private const AVAILABLE_AFTER_GRADUATION = [
        'certificates.download',
        'dashboard.index',
        'enrollments.index',
        'enrollments.show',
        'notifications.index',
        'notifications.markAllAsRead',
        'notifications.markAsRead',
        'notifications.show',
        'settings.avatar.destroy',
        'settings.avatar.store',
        'settings.password.update',
        'settings.profile.edit',
        'settings.profile.update',
        // コーチ・管理者用。受講生は EnrollmentNotePolicy が拒否する
        'enrollment-notes.destroy',
        'enrollment-notes.edit',
        'enrollment-notes.update',
        'enrollments.notes.store',
        // 卒業した受講生は purchase-meeting-quota Gate が拒否し、直前の画面へ戻して理由を出す(S-A-03)
        'meeting-quota.checkout.create',
        'meeting-quota.checkout.select',
    ];

    public function test_every_student_route_is_guarded_unless_listed_as_available_after_graduation(): void
    {
        $unguarded = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => $this->isReachableByStudent($route))
            ->reject(fn (RoutingRoute $route) => in_array(
                EnsureActiveLearning::class,
                Route::gatherRouteMiddleware($route),
                true,
            ))
            ->map(fn (RoutingRoute $route) => $route->getName())
            ->sort()
            ->values()
            ->all();

        $expected = self::AVAILABLE_AFTER_GRADUATION;
        sort($expected);

        $this->assertSame($expected, $unguarded);
    }

    #[DataProvider('planFeatureRoutes')]
    public function test_graduated_student_cannot_open_plan_feature(string $routeName): void
    {
        $student = User::factory()->student()->graduated()->create();

        $this->actingAs($student)->get(route($routeName))->assertForbidden();
    }

    #[DataProvider('planFeatureRoutes')]
    public function test_in_progress_student_can_open_plan_feature(string $routeName): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->get(route($routeName))->assertOk();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function planFeatureRoutes(): array
    {
        return [
            '資格カタログ' => ['certifications.index'],
            '教材閲覧' => ['learning.index'],
            '模試' => ['mock-exam.fallback.index'],
            '模試の受験履歴' => ['mock-exam-sessions.index'],
            '面談一覧' => ['meetings.index'],
            '面談予約' => ['meetings.fallback.create'],
            'チャット' => ['chat.index'],
            '質問掲示板' => ['qa-board.index'],
            'AI 相談' => ['ai-chat.index'],
        ];
    }

    public function test_graduated_student_cannot_practice_questions(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $this->actingAs($student)->get(route('quiz.drills.index', $enrollment))->assertForbidden();
        $this->actingAs($student)->get(route('quiz.history.index', $enrollment))->assertForbidden();
    }

    public function test_graduated_student_cannot_view_own_meeting(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create();

        $this->actingAs($student)->get(route('meetings.show', $meeting))->assertForbidden();
    }

    public function test_graduated_student_cannot_cancel_own_meeting(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create();

        $this->actingAs($student)->post(route('meetings.cancel', $meeting))->assertForbidden();

        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
    }

    public function test_coach_and_admin_can_still_handle_meeting_of_graduated_student(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $this->actingAs(User::factory()->admin()->create())->get(route('meetings.show', $meeting))->assertOk();
        $this->actingAs($coach)->get(route('meetings.show', $meeting))->assertOk();
        $this->actingAs($coach)->post(route('meetings.cancel', $meeting))
            ->assertRedirect(route('meetings.show', $meeting));

        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }

    public function test_graduated_student_can_use_features_available_after_graduation(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->for(Certification::factory()->published()->create())
            ->passed()
            ->create();

        $this->actingAs($student);
        $this->get(route('dashboard.index'))->assertOk()->assertViewIs('dashboard.graduated');
        $this->get(route('settings.profile.edit'))->assertOk();
        $this->get(route('notifications.index'))->assertOk();
        $this->get(route('enrollments.index'))->assertOk();
        $this->get(route('enrollments.show', $enrollment))->assertOk();
    }

    public function test_graduated_student_can_download_own_certificate(): void
    {
        Storage::fake('private');
        $student = User::factory()->student()->graduated()->create();
        $certificate = $this->createCertificateWithPdf($student, Certification::factory()->published()->create());

        $this->actingAs($student)->get(route('certificates.download', $certificate))->assertOk();
    }

    /**
     * 認証が必要なルートのうち、コーチ・管理者専用でないもの。
     */
    private function isReachableByStudent(RoutingRoute $route): bool
    {
        $middleware = $route->gatherMiddleware();

        if (! in_array('auth', $middleware, true)) {
            return false;
        }

        $role = collect($middleware)->first(fn (string $name) => str_starts_with($name, 'role:'));

        return $role === null || str_contains($role, 'student');
    }
}
