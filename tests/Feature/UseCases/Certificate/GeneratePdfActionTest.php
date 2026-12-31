<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Certificate;

use App\Exceptions\Certification\CertificateGenerationFailedException;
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
use PHPUnit\Framework\Attributes\DataProvider;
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
            $this->fail('CertificateGenerationFailedException が投げられていません。');
        } catch (CertificateGenerationFailedException $e) {
            $this->assertSame('修了証 PDF の生成に失敗しました。時間をおいてもう一度お試しください。', $e->getMessage());
        }

        Storage::disk(GeneratePdfAction::DISK)->assertMissing('certificates/test.pdf');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function storingFailures(): array
    {
        return [
            'put が false を返す' => [false],
            'put が例外を投げる' => [true],
        ];
    }

    #[DataProvider('storingFailures')]
    public function test_deletes_partial_file_and_throws_500_when_storing_fails(bool $throws): void
    {
        $certificate = $this->createCertificate();
        $real = Storage::disk(GeneratePdfAction::DISK);
        $disk = Mockery::mock($real)->makePartial();
        $disk->shouldReceive('put')->once()->andReturnUsing(function (string $path) use ($real, $throws): bool {
            $real->put($path, '%PDF-partial');

            return $throws ? throw new \RuntimeException('disk full') : false;
        });
        Storage::set(GeneratePdfAction::DISK, $disk);

        try {
            app(GeneratePdfAction::class)($certificate);
            $this->fail('CertificateGenerationFailedException が投げられていません。');
        } catch (CertificateGenerationFailedException $e) {
            $this->assertSame(500, $e->getStatusCode());
        }

        $this->assertFalse($real->exists('certificates/test.pdf'));
    }

    public function test_original_exception_is_thrown_even_when_deleting_partial_file_fails(): void
    {
        $certificate = $this->createCertificate();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->once()->andReturnFalse();
        $disk->shouldReceive('delete')->once()->with('certificates/test.pdf')->andThrow(new \RuntimeException('delete error'));
        Storage::shouldReceive('disk')->with(GeneratePdfAction::DISK)->andReturn($disk);

        $this->expectException(CertificateGenerationFailedException::class);

        app(GeneratePdfAction::class)($certificate);
    }
}
