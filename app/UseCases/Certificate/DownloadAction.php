<?php

declare(strict_types=1);

namespace App\UseCases\Certificate;

use App\Exceptions\Certification\CertificatePdfNotFoundException;
use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 修了証 PDF をファイル添付形式(Content-Disposition: attachment)で返すユースケース。
 * ファイル名は `certificate-{修了証 ID}.pdf`(ID は ULID)。
 * 認可(本人 / 担当コーチ / 管理者)は Controller の CertificatePolicy::download で判定済の前提。
 */
final class DownloadAction
{
    /**
     * @throws CertificatePdfNotFoundException PDF ファイルが保管領域に無い
     */
    public function __invoke(Certificate $certificate): StreamedResponse
    {
        $disk = Storage::disk(GeneratePdfAction::DISK);

        if ($certificate->pdf_path === '' || ! $disk->exists($certificate->pdf_path)) {
            throw new CertificatePdfNotFoundException;
        }

        return $disk->download($certificate->pdf_path, "certificate-{$certificate->id}.pdf", [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
