<?php

declare(strict_types=1);

namespace App\Support;

/**
 * キューで送る通知・メールに共通のリトライ設定。
 *
 * 一時的な失敗(SMTP 障害など)は、30 秒 → 2 分 → 10 分と待ち時間を延ばしながら再試行する(初回を含めて 4 回)。
 * 4 回とも失敗したら failed_jobs に記録し、`php artisan queue:retry` で再投入できる。
 *
 * $timeout は config/queue.php の retry_after(90 秒)より短くする。長いと、処理中のジョブを別の worker が
 * 放置されたものとみなして二重に実行する。
 */
trait RetriesDelivery
{
    public int $tries = 4;

    public int $timeout = 60;

    /**
     * @return list<int> 再試行までの待ち時間(秒)
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }
}
