<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnrollmentGoal>
 */
class EnrollmentGoalFactory extends Factory
{
    protected $model = EnrollmentGoal::class;

    /**
     * 既定は「未達成・期日あり」の目標。
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'title' => fake()->randomElement([
                '過去問 5 年分を解き終える',
                '模試で合格点を超える',
                '苦手分野の Section を全て読み終える',
                '毎日 30 分学習を 2 週間続ける',
            ]),
            'description' => null,
            'target_date' => now()->addDays(fake()->numberBetween(7, 60))->toDateString(),
            'achieved_at' => null,
        ];
    }

    public function forEnrollment(Enrollment $enrollment): static
    {
        return $this->state(fn () => ['enrollment_id' => $enrollment->id]);
    }

    public function achieved(): static
    {
        return $this->state(fn () => ['achieved_at' => now()]);
    }

    public function withoutTargetDate(): static
    {
        return $this->state(fn () => ['target_date' => null]);
    }
}
