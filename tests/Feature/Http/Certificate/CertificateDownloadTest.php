<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Models\Certification;
use App\Models\User;
use App\UseCases\Certificate\GeneratePdfAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateTestHelpers;
use Tests\TestCase;

/**
 * 修了証 PDF ダウンロード(GET /certificates/{certificate}/download)の認可と配信形式を検証する。
 */
class CertificateDownloadTest extends TestCase
{
    use CertificateTestHelpers;
    use RefreshDatabase;

    private User $student;

    private Certification $certification;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(GeneratePdfAction::DISK);

        $this->student = User::factory()->student()->inProgress()->create(['name' => '山田 太郎']);
        $this->certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
    }

    public function test_student_can_download_own_certificate_as_attachment(): void
    {
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification, '%PDF-1.4 own');

        $response = $this->actingAs($this->student)->get(route('certificates.download', $certificate));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString(
            rawurlencode('修了証_基本情報技術者試験_山田 太郎.pdf'),
            (string) $response->headers->get('Content-Disposition'),
        );
        $this->assertSame('%PDF-1.4 own', $response->streamedContent());
    }

    public function test_graduated_student_can_download_own_certificate(): void
    {
        $graduated = User::factory()->student()->graduated()->create();
        $certificate = $this->createCertificateWithPdf($graduated, $this->certification);

        $this->actingAs($graduated)
            ->get(route('certificates.download', $certificate))
            ->assertOk();
    }

    public function test_student_cannot_download_other_students_certificate(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $certificate = $this->createCertificateWithPdf($other, $this->certification);

        $this->actingAs($this->student)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();
    }

    public function test_assigned_coach_can_download_certificate(): void
    {
        $coach = User::factory()->coach()->create();
        $this->attachCoach($this->certification, $coach);
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);

        $this->actingAs($coach)
            ->get(route('certificates.download', $certificate))
            ->assertOk();
    }

    public function test_coach_cannot_download_certificate_of_unassigned_certification(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCertification = Certification::factory()->published()->create();
        $this->attachCoach($otherCertification, $coach);
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);

        $this->actingAs($coach)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();
    }

    public function test_coach_whose_assignment_ended_cannot_download_certificate(): void
    {
        $coach = User::factory()->coach()->create();
        $this->attachCoach($this->certification, $coach, now()->subDay());
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);

        $this->actingAs($coach)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();
    }

    public function test_admin_can_download_any_certificate(): void
    {
        $admin = User::factory()->admin()->create();
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);

        $this->actingAs($admin)
            ->get(route('certificates.download', $certificate))
            ->assertOk();
    }

    public function test_returns_404_when_pdf_file_is_missing(): void
    {
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);
        Storage::disk(GeneratePdfAction::DISK)->delete($certificate->pdf_path);

        $this->actingAs($this->student)
            ->get(route('certificates.download', $certificate))
            ->assertNotFound();

        $this->actingAs($this->student)
            ->getJson(route('certificates.download', $certificate))
            ->assertNotFound()
            ->assertJson(['message' => '修了証 PDF が見つかりません。お手数ですが管理者にお問い合わせください。']);
    }

    public function test_unauthorized_user_gets_403_even_when_pdf_file_is_missing(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $certificate = $this->createCertificateWithPdf($other, $this->certification);
        Storage::disk(GeneratePdfAction::DISK)->delete($certificate->pdf_path);

        $this->actingAs($this->student)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();
    }

    public function test_returns_404_for_unknown_certificate(): void
    {
        $this->actingAs($this->student)
            ->get('/certificates/01JZZZZZZZZZZZZZZZZZZZZZZZ/download')
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $certificate = $this->createCertificateWithPdf($this->student, $this->certification);

        $this->get(route('certificates.download', $certificate))
            ->assertRedirect('/login');
    }
}
