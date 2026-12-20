<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Certificate;

use App\Exceptions\Certification\CertificatePdfGenerationException;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Certificate\CertificatePdfRenderer;
use App\UseCases\Certificate\GeneratePdfAction;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class GeneratePdfActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(GeneratePdfAction::DISK);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function createCertificate(): Certificate
    {
        $student = User::factory()->student()->inProgress()->create(['name' => '山田 太郎']);
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->passed()->create();

        return Certificate::factory()->forEnrollment($enrollment)->create([
            'pdf_path' => 'certificates/test.pdf',
            'issued_at' => '2026-12-20 10:00:00',
        ]);
    }

    public function test_generates_pdf_and_stores_it_in_private_disk(): void
    {
        $certificate = $this->createCertificate();

        app(GeneratePdfAction::class)($certificate);

        Storage::disk(GeneratePdfAction::DISK)->assertExists('certificates/test.pdf');
        $pdf = Storage::disk(GeneratePdfAction::DISK)->get('certificates/test.pdf');
        $this->assertStringStartsWith('%PDF-', (string) $pdf);
    }

    public function test_pdf_template_shows_only_name_certification_and_issued_date(): void
    {
        $certificate = $this->createCertificate();
        $certificate->certification->update(['description' => '資格説明マーカー']);

        $html = view('certificates.pdf', ['certificate' => $certificate->fresh()])->render();

        $this->assertStringContainsString('山田 太郎', $html);
        $this->assertStringContainsString('基本情報技術者試験', $html);
        $this->assertStringContainsString('2026 年 12 月 20 日', $html);
        $this->assertStringNotContainsString('資格説明マーカー', $html);
        $this->assertStringNotContainsString($certificate->enrollment_id, $html);
    }

    public function test_throws_and_stores_nothing_when_rendering_fails(): void
    {
        $certificate = $this->createCertificate();
        $renderer = Mockery::mock(CertificatePdfRenderer::class);
        $renderer->shouldReceive('render')->andThrow(new \RuntimeException('mpdf error'));
        $this->app->instance(CertificatePdfRenderer::class, $renderer);

        try {
            app(GeneratePdfAction::class)($certificate);
            $this->fail('CertificatePdfGenerationException が投げられていません。');
        } catch (CertificatePdfGenerationException $e) {
            $this->assertSame('修了証 PDF の生成に失敗しました。時間をおいてもう一度お試しください。', $e->getMessage());
        }

        Storage::disk(GeneratePdfAction::DISK)->assertMissing('certificates/test.pdf');
    }

    public function test_throws_when_storing_fails(): void
    {
        $certificate = $this->createCertificate();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturnFalse();
        Storage::shouldReceive('disk')->with(GeneratePdfAction::DISK)->andReturn($disk);

        $this->expectException(CertificatePdfGenerationException::class);

        app(GeneratePdfAction::class)($certificate);
    }
}
