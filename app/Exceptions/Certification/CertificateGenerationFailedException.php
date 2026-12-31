<?php

declare(strict_types=1);

namespace App\Exceptions\Certification;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 修了証 PDF の生成・保存に失敗した際の例外（HTTP 500）。
 * `Certificate\GeneratePdfAction` から throw され、修了証受領のトランザクションごと巻き戻す（修了証は未発行のまま）。
 */
final class CertificateGenerationFailedException extends HttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(500, '修了証 PDF の生成に失敗しました。時間をおいてもう一度お試しください。', $previous);
    }
}
