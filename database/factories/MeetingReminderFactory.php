<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\Models\MeetingReminder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetingReminder>
 */
class MeetingReminderFactory extends Factory
{
    protected $model = MeetingReminder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'meeting_id' => Meeting::factory(),
            'window' => MeetingReminderWindow::Eve->value,
            'sent_at' => now(),
        ];
    }

    public function forMeeting(Meeting $meeting): static
    {
        return $this->state(fn () => ['meeting_id' => $meeting->id]);
    }

    public function window(MeetingReminderWindow $window): static
    {
        return $this->state(fn () => ['window' => $window->value]);
    }
}
