<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Certificate;
use App\UseCases\Certificate\GeneratePdfAction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * 発行済の修了証すべてに、PDF 実体をプライベート保管領域(`private` disk)へ生成するシーダー。
 *
 * `EnrollmentSeeder` / `CertificateSeeder` は修了証レコードだけを作るため、本 Seeder で PDF を揃えて
 * 本人 / 担当コーチ / 管理者のダウンロード成功と、担当外コーチの 403 を画面から確認できる状態にする。
 * 修了証は担当コーチの異なる資格(coach@ のみ担当 / coach2@ のみ担当 / 両名担当)に分かれて投入される。
 *
 * 再実行しても、既に PDF がある修了証は作り直さない。
 *
 * 依存順序: `EnrollmentSeeder` → `CertificateSeeder` → 本 Seeder。
 */
final class CertificatePdfSeeder extends Seeder
{
    public function run(GeneratePdfAction $generatePdf): void
    {
        $disk = Storage::disk(GeneratePdfAction::DISK);
        $generated = 0;

        Certificate::query()
            ->with(['user', 'certification'])
            ->orderBy('issued_at')
            ->each(function (Certificate $certificate) use ($disk, $generatePdf, &$generated) {
                if ($disk->exists($certificate->pdf_path)) {
                    return;
                }

                $generatePdf($certificate);
                $generated++;
            });

        $this->command?->info("CertificatePdfSeeder: 修了証 PDF を {$generated} 件生成しました。");
    }
}
