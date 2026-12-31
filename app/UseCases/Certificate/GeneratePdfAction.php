<?php

declare(strict_types=1);

namespace App\UseCases\Certificate;

use App\Exceptions\Certification\CertificateGenerationFailedException;
use App\Models\Certificate;
use App\Services\Certificate\CertificatePdfRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 修了証 PDF を生成し、プライベート保管領域(`private` disk)の `pdf_path` に保存するユースケース。
 *
 * 修了証受領フロー(`\App\UseCases\Enrollment\ReceiveCertificateAction`)のトランザクション内から呼ばれる。
 * 失敗時は CertificateGenerationFailedException を投げ、呼び出し側のトランザクションごと巻き戻させる。
 * 保存に失敗した場合は、書き込み途中の部分ファイルを削除してから例外を投げる。
 */
final class GeneratePdfAction
{
    public const DISK = 'private';

    public function __construct(private readonly CertificatePdfRenderer $renderer) {}

    /**
     * @throws CertificateGenerationFailedException PDF の生成または保存に失敗した
     */
    public function __invoke(Certificate $certificate): void
    {
        try {
            $pdf = $this->renderer->render($certificate);
        } catch (\Throwable $e) {
            $this->logFailure($certificate, 'render', $e);

            throw new CertificateGenerationFailedException($e);
        }

        $this->store($certificate, $pdf);
    }

    private function store(Certificate $certificate, string $pdf): void
    {
        $previous = null;

        try {
            if (Storage::disk(self::DISK)->put($certificate->pdf_path, $pdf)) {
                return;
            }
        } catch (\Throwable $e) {
            $previous = $e;
        }

        $this->logFailure($certificate, 'store', $previous);
        $this->deletePartialFile($certificate);

        throw new CertificateGenerationFailedException($previous);
    }

    /**
     * 削除の失敗で元の例外を隠さないよう、ここでの例外はログに残すだけにする。
     */
    private function deletePartialFile(Certificate $certificate): void
    {
        try {
            Storage::disk(self::DISK)->delete($certificate->pdf_path);
        } catch (\Throwable $e) {
            $this->logFailure($certificate, 'cleanup', $e);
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
