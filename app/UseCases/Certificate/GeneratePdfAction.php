<?php

declare(strict_types=1);

namespace App\UseCases\Certificate;

use App\Exceptions\Certification\CertificatePdfGenerationException;
use App\Models\Certificate;
use App\Services\Certificate\CertificatePdfRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 修了証 PDF を生成し、プライベート保管領域(`private` disk)の `pdf_path` に保存するユースケース。
 *
 * 修了証受領フロー(`\App\UseCases\Enrollment\ReceiveCertificateAction`)のトランザクション内から呼ばれる。
 * 失敗時は CertificatePdfGenerationException を投げ、呼び出し側のトランザクションごと巻き戻させる。
 * 保存は最後に 1 回だけ行うので、例外時に中途半端なファイルは残らない。
 */
final class GeneratePdfAction
{
    public const DISK = 'private';

    public function __construct(private readonly CertificatePdfRenderer $renderer) {}

    /**
     * @throws CertificatePdfGenerationException PDF の生成または保存に失敗した
     */
    public function __invoke(Certificate $certificate): void
    {
        try {
            $pdf = $this->renderer->render($certificate);
        } catch (\Throwable $e) {
            $this->logFailure($certificate, 'render', $e);

            throw new CertificatePdfGenerationException($e);
        }

        if (! Storage::disk(self::DISK)->put($certificate->pdf_path, $pdf)) {
            $this->logFailure($certificate, 'store', null);

            throw new CertificatePdfGenerationException;
        }
    }

    private function logFailure(Certificate $certificate, string $step, ?\Throwable $e): void
    {
        Log::error('修了証 PDF の生成に失敗しました。', [
            'step' => $step,
            'certificate_id' => $certificate->id,
            'enrollment_id' => $certificate->enrollment_id,
            'pdf_path' => $certificate->pdf_path,
            'exception' => $e?->getMessage(),
        ]);
    }
}
