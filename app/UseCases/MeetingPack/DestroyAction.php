<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Exceptions\MeetingPack\MeetingPackNotDeletableException;
use App\Models\MeetingPack;
use Illuminate\Support\Facades\DB;

/**
 * 面談パックを物理削除するユースケース。下書き / アーカイブのみ削除可能で、公開中は削除できない。
 * 購入記録がある面談パックも、会計監査のため削除できない(論理削除した購入記録も数える)。
 */
final class DestroyAction
{
    /**
     * @throws MeetingPackNotDeletableException 公開中、または購入記録がある面談パック
     */
    public function __invoke(MeetingPack $plan): void
    {
        if ($plan->status === MeetingPackStatus::Published) {
            throw MeetingPackNotDeletableException::published();
        }

        if ($plan->payments()->withTrashed()->exists()) {
            throw MeetingPackNotDeletableException::hasPayments();
        }

        DB::transaction(fn () => $plan->delete());
    }
}
