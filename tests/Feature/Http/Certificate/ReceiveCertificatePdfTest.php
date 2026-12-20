<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Enums\EnrollmentStatus;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\Certificate\CertificatePdfRenderer;
use App\UseCases\Certificate\GeneratePdfAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * 修了証受領(POST /enrollments/{enrollment}/receive-certificate)の直後に PDF が生成されること、
 * 生成に失敗したら修了証が発行されない状態に保たれることを検証する。
 */
class ReceiveCertificatePdfTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(GeneratePdfAction::DISK);

        $this->student = User::factory()->student()->inProgress()->create(['name' => '山田 太郎']);
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
        $this->enrollment = Enrollment::factory()->for($this->student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($this->enrollment)->for($exam)->create(['pass' => true]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_pdf_is_generated_right_after_receiving_certificate_and_can_be_downloaded(): void
    {
        $this->actingAs($this->student)
            ->post(route('enrollments.receiveCertificate', $this->enrollment))
            ->assertRedirect(route('enrollments.show', $this->enrollment))
            ->assertSessionHas('success');

        $certificate = Certificate::query()->where('enrollment_id', $this->enrollment->id)->sole();
        Storage::disk(GeneratePdfAction::DISK)->assertExists($certificate->pdf_path);
        $this->assertStringStartsWith('%PDF-', (string) Storage::disk(GeneratePdfAction::DISK)->get($certificate->pdf_path));

        $response = $this->actingAs($this->student)->get(route('certificates.download', $certificate));
        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $response->streamedContent());
    }

    public function test_enrollment_detail_shows_download_link_after_receiving(): void
    {
        $this->actingAs($this->student)->post(route('enrollments.receiveCertificate', $this->enrollment));

        $certificate = Certificate::query()->where('enrollment_id', $this->enrollment->id)->sole();

        $this->actingAs($this->student)
            ->get(route('enrollments.show', $this->enrollment))
            ->assertOk()
            ->assertSee(route('certificates.download', $certificate), false)
            ->assertSee('修了証 PDF をダウンロード');
    }

    public function test_certificate_is_not_issued_when_pdf_generation_fails(): void
    {
        $renderer = Mockery::mock(CertificatePdfRenderer::class);
        $renderer->shouldReceive('render')->andThrow(new \RuntimeException('mpdf error'));
        $this->app->instance(CertificatePdfRenderer::class, $renderer);

        $this->actingAs($this->student)
            ->post(route('enrollments.receiveCertificate', $this->enrollment))
            ->assertRedirect(route('enrollments.show', $this->enrollment))
            ->assertSessionHas('error', '修了証 PDF の生成に失敗しました。時間をおいてもう一度お試しください。');

        $this->assertDatabaseMissing('certificates', ['enrollment_id' => $this->enrollment->id]);
        $this->assertSame(EnrollmentStatus::Learning, $this->enrollment->fresh()->status);
        $this->assertNull($this->enrollment->fresh()->passed_at);
        $this->assertDatabaseMissing('enrollment_status_logs', [
            'enrollment_id' => $this->enrollment->id,
            'to_status' => EnrollmentStatus::Passed->value,
        ]);
        $this->assertSame([], Storage::disk(GeneratePdfAction::DISK)->allFiles());
    }

    public function test_student_can_retry_after_pdf_generation_failure(): void
    {
        $renderer = Mockery::mock(CertificatePdfRenderer::class);
        $renderer->shouldReceive('render')->once()->andThrow(new \RuntimeException('mpdf error'));
        $this->app->instance(CertificatePdfRenderer::class, $renderer);

        $this->actingAs($this->student)->post(route('enrollments.receiveCertificate', $this->enrollment));

        $this->app->forgetInstance(CertificatePdfRenderer::class);
        $this->app->instance(CertificatePdfRenderer::class, new CertificatePdfRenderer);

        $this->actingAs($this->student)
            ->post(route('enrollments.receiveCertificate', $this->enrollment))
            ->assertSessionHas('success');

        $certificate = Certificate::query()->where('enrollment_id', $this->enrollment->id)->sole();
        Storage::disk(GeneratePdfAction::DISK)->assertExists($certificate->pdf_path);
    }

    public function test_second_receive_is_rejected_and_does_not_issue_another_certificate(): void
    {
        $this->actingAs($this->student)->post(route('enrollments.receiveCertificate', $this->enrollment));

        $this->actingAs($this->student)
            ->post(route('enrollments.receiveCertificate', $this->enrollment))
            ->assertForbidden();

        $this->assertSame(1, Certificate::query()->where('enrollment_id', $this->enrollment->id)->count());
        $this->assertCount(1, Storage::disk(GeneratePdfAction::DISK)->allFiles());
    }
}
