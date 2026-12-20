<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use RuntimeException;

/**
 * 公開中でない(下書き / アーカイブ / 削除済み)面談パックを購入しようとしたときの例外。
 */
final class MeetingPackNotPurchasableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('選択された面談パックは現在購入できません。');
    }
}
