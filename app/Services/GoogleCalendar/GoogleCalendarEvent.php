<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use Carbon\CarbonInterface;

/**
 * コーチの Google カレンダーへ登録する予定 1 件分の内容。
 */
final class GoogleCalendarEvent
{
    public function __construct(
        public readonly string $summary,
        public readonly string $description,
        public readonly CarbonInterface $start,
        public readonly CarbonInterface $end,
        public readonly ?string $location = null,
    ) {}
}
