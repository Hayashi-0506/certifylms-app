<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\UseCases\Certificate\GeneratePdfAction;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 修了証 PDF まわりのテスト用ヘルパ。`Storage::fake('private')` を済ませた前提で使う。
 */
trait CertificateTestHelpers
{
    protected function attachCoach(Certification $certification, User $coach, ?\DateTimeInterface $unassignedAt = null): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now()->subMonth(),
            'unassigned_at' => $unassignedAt,
        ]);
    }

    /**
     * 修了済の受講登録と修了証を作り、PDF 実体(ダミーのバイト列)を保管領域に置く。
     */
    protected function createCertificateWithPdf(User $student, Certification $certification, string $content = '%PDF-1.4 dummy'): Certificate
    {
        $enrollment = Enrollment::factory()->for($student)->for($certification)->passed()->create();

        $certificate = Certificate::factory()->forEnrollment($enrollment)->create([
            'pdf_path' => 'certificates/'.Str::ulid().'.pdf',
        ]);

        Storage::disk(GeneratePdfAction::DISK)->put($certificate->pdf_path, $content);

        return $certificate;
    }
}
