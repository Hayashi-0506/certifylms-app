<?php

declare(strict_types=1);

namespace App\Services\Certificate;

use App\Models\Certificate;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * 修了証 PDF のバイト列を作る。
 *
 * 提供済みテンプレート `resources/views/certificates/pdf.blade.php` を HTML として描画し、mPDF で A4 横の PDF にする。
 * 日本語は mPDF 同梱の Sun-ExtA フォント(CJK を含む)を埋め込んで表示する。外部フォントの追加は不要。
 */
class CertificatePdfRenderer
{
    /**
     * @throws \Throwable テンプレートの描画や PDF 化に失敗した場合(呼び出し側で発行失敗として扱う)
     */
    public function render(Certificate $certificate): string
    {
        $certificate->loadMissing(['user', 'certification']);

        $html = view('certificates.pdf', ['certificate' => $certificate])->render();

        $tempDir = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'ja',
            'format' => 'A4-L',
            'default_font' => 'sun-exta',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => 15,
            'margin_bottom' => 15,
            'tempDir' => $tempDir,
        ]);

        $mpdf->SetTitle('修了証');
        $mpdf->SetCreator(config('app.name', 'Certify LMS'));
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
