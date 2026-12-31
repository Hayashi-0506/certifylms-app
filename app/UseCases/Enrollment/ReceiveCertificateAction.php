<?php

declare(strict_types=1);

namespace App\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificateGenerationFailedException;
use App\Exceptions\Enrollment\CompletionNotEligibleException;
use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CompletionEligibilityService;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Certificate\GeneratePdfAction as GenerateCertificatePdfAction;
use App\UseCases\Certificate\IssueAction as IssueCertificateAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 受講生本人による「修了証を受け取る」自己発火 Action。
 *
 * Controller の `$this->authorize('receiveCertificate', $enrollment)` で本人 + status==Learning を判定済の前提。
 * 本 Action はデータ整合性(`CompletionEligibilityService` の合格判定)のみ実施し、認可は Policy 側に委譲する。
 *
 * 処理フロー(すべて DB::transaction() 内):
 * 1. CompletionEligibilityService::isEligible でガード(false なら CompletionNotEligibleException 409)
 * 2. Enrollment を status=passed / passed_at=now() に更新
 * 3. EnrollmentStatusLog 記録(from=learning / to=passed / changed_by=本人 / reason='受講生による修了証受領')
 * 4. IssueCertificateAction を呼んで Certificate 発行
 * 5. GenerateCertificatePdfAction で修了証 PDF を生成し、プライベート保管領域に保存
 *
 * PDF の生成・保存に失敗した場合は CertificateGenerationFailedException でトランザクションごと巻き戻す。
 * 修了証は発行されず、受講登録も学習中のまま残るので、受講生は同じ画面から受領をやり直せる。
 * PDF の保存後にコミットが失敗した場合は、保存した PDF を削除して孤立ファイルを残さない。
 *
 * 修了通知は送らない: 本人の操作直後のリダイレクト先画面で修了証 PDF DL リンクを提示するため、別途通知は冗長。
 */
final class ReceiveCertificateAction
{
    public function __construct(
        private readonly CompletionEligibilityService $eligibility,
        private readonly EnrollmentStatusChangeService $statusChanger,
        private readonly IssueCertificateAction $issueCertificate,
        private readonly GenerateCertificatePdfAction $generatePdf,
    ) {}

    /**
     * @throws CompletionNotEligibleException 公開模試すべてに合格していない
     * @throws EnrollmentNotLearningException Policy の事前判定漏れに対する整合性ガード
     * @throws CertificateGenerationFailedException 修了証 PDF の生成・保存に失敗した(修了証は未発行のまま)
     */
    public function __invoke(Enrollment $enrollment): Certificate
    {
        if ($enrollment->status !== EnrollmentStatus::Learning) {
            throw new EnrollmentNotLearningException;
        }

        if (! $this->eligibility->isEligible($enrollment)) {
            throw new CompletionNotEligibleException;
        }

        $storedPdfPath = null;

        try {
            return DB::transaction(function () use ($enrollment, &$storedPdfPath) {
                $enrollment->update([
                    'status' => EnrollmentStatus::Passed->value,
                    'passed_at' => now(),
                ]);

                $this->statusChanger->recordStatusChange(
                    $enrollment,
                    fromStatus: EnrollmentStatus::Learning,
                    toStatus: EnrollmentStatus::Passed,
                    changedBy: $enrollment->user,
                    reason: '受講生による修了証受領',
                );

                $certificate = ($this->issueCertificate)($enrollment->refresh());

                ($this->generatePdf)($certificate);
                $storedPdfPath = $certificate->pdf_path;

                return $certificate;
            });
        } catch (\Throwable $e) {
            if ($storedPdfPath !== null) {
                Storage::disk(GenerateCertificatePdfAction::DISK)->delete($storedPdfPath);
            }

            throw $e;
        }
    }
}
