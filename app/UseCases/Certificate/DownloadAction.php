<?php

declare(strict_types=1);

namespace App\UseCases\Certificate;

use App\Exceptions\Certification\CertificatePdfNotFoundException;
use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 修了証 PDF をファイル添付形式(Content-Disposition: attachment)で返すユースケース。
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

        // 日本語ファイル名は filename* で渡し、非対応クライアント向けの filename は ASCII の固定名にする
        return $disk->download($certificate->pdf_path, null, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $this->fileName($certificate),
                'certificate.pdf',
            ),
        ]);
    }

    /**
     * 例: 「修了証_基本情報技術者試験_山田 太郎.pdf」。ファイル名に使えない記号は「_」に置き換える。
     */
    private function fileName(Certificate $certificate): string
    {
        $certificate->loadMissing(['user', 'certification']);

        $parts = array_filter([
            '修了証',
            $certificate->certification?->name,
            $certificate->user?->name,
        ]);

        $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]/u', '_', implode('_', $parts)) ?? '修了証';

        return $name.'.pdf';
    }
}
