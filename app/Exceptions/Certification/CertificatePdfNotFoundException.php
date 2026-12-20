<?php

declare(strict_types=1);

namespace App\Exceptions\Certification;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 修了証レコードはあるが、PDF ファイルがプライベート保管領域に見つからない際の例外（HTTP 404）。
 * `Certificate\DownloadAction` から throw される。
 */
final class CertificatePdfNotFoundException extends NotFoundHttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('修了証 PDF が見つかりません。お手数ですが管理者にお問い合わせください。', $previous);
    }
}
