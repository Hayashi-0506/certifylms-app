<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Certification;
use App\Models\Meeting;
use App\UseCases\Meeting\FetchAvailabilityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\MeetingTestHelpers;
use Tests\TestCase;

#[Group('external-api')]
class FetchAvailabilityActionTest extends TestCase
{
    use MeetingTestHelpers;
    use RefreshDatabase;

    public function test_returns_slots_of_coaches_for_enrolled_certification(): void
    {
        // Arrange: 受講中の資格のコーチ 2 人(うち 1 人は 10 時に予約済み)と、別の資格のコーチ 1 人
        $this->fakeGoogleCalendar();
        $certification = Certification::factory()->published()->create();
        $this->bookableCoach($certification);
        $booked = $this->bookableCoach($certification);
        $this->bookableCoach(Certification::factory()->published()->create());
        Meeting::factory()->reserved()->forCoach($booked)->create(['scheduled_at' => $this->nextMonday(10)]);

        // Act
        $slots = app(FetchAvailabilityAction::class)(
            $this->learningEnrollment($certification),
            $this->nextMonday(0),
        );

        // Assert
        $this->assertSame(
            ['09:00-10:00' => 2, '10:00-11:00' => 1, '11:00-12:00' => 2],
            $slots->mapWithKeys(fn (array $slot) => [
                $slot['slot_start']->format('H:i').'-'.$slot['slot_end']->format('H:i') => $slot['available_coach_count'],
            ])->all(),
        );
    }

    public function test_returns_empty_when_no_slot_on_the_day(): void
    {
        $this->fakeGoogleCalendar();
        $certification = Certification::factory()->published()->create();
        $this->bookableCoach($certification);

        $slots = app(FetchAvailabilityAction::class)(
            $this->learningEnrollment($certification),
            $this->nextMonday(0)->addDay(),
        );

        $this->assertTrue($slots->isEmpty());
    }
}
