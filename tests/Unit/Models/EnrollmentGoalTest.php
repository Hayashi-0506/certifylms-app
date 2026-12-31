<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EnrollmentGoal のリレーション・達成判定・表示順 scope を検証する。
 */
class EnrollmentGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_relation_and_is_achieved(): void
    {
        $enrollment = Enrollment::factory()->create();
        $open = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();
        $achieved = EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->create();

        $this->assertSame($enrollment->id, $open->enrollment->id);
        $this->assertFalse($open->isAchieved());
        $this->assertTrue($achieved->isAchieved());
        $this->assertCount(2, $enrollment->goals);
    }

    public function test_display_order_puts_open_first_then_nearest_target_date_then_no_date_then_achieved(): void
    {
        $enrollment = Enrollment::factory()->create();
        $make = fn (string $title, array $attrs) => EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => $title] + $attrs);

        $make('achieved-near', ['target_date' => now()->addDay()->toDateString(), 'achieved_at' => now()]);
        $make('open-no-date-old', ['target_date' => null, 'created_at' => now()->subDays(2)]);
        $make('open-far', ['target_date' => now()->addDays(20)->toDateString()]);
        $make('open-no-date-new', ['target_date' => null, 'created_at' => now()]);
        $make('open-overdue', ['target_date' => now()->subDays(2)->toDateString()]);
        $make('open-near', ['target_date' => now()->addDays(2)->toDateString()]);

        $this->assertSame(
            ['open-overdue', 'open-near', 'open-far', 'open-no-date-new', 'open-no-date-old', 'achieved-near'],
            $enrollment->goals()->pluck('title')->all(),
        );
        $this->assertSame(
            $enrollment->goals()->pluck('title')->all(),
            EnrollmentGoal::query()->displayOrder()->pluck('title')->all(),
        );
    }

    public function test_display_order_puts_newer_goal_first_on_same_target_date(): void
    {
        $enrollment = Enrollment::factory()->create();
        $date = now()->addDays(7)->toDateString();
        $make = fn (string $title, array $attrs) => EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => $title, 'target_date' => $date] + $attrs);

        $make('middle', ['created_at' => now()->subDays(2)]);
        $make('oldest', ['created_at' => now()->subDays(3)]);
        $make('newest', ['created_at' => now()->subDay()]);

        $this->assertSame(['newest', 'middle', 'oldest'], $enrollment->goals()->pluck('title')->all());
    }
}
