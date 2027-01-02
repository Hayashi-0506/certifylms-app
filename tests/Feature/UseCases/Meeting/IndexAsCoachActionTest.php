<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAsCoachAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexAsCoachActionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param list<string> $expected 一覧に出る面談(表示順)
     */
    #[DataProvider('filterProvider')]
    public function test_lists_meetings_of_coach_by_filter(string $filter, array $expected): void
    {
        // Arrange: 本人宛の面談 4 件と、他のコーチ宛の面談 1 件
        $coach = User::factory()->coach()->inProgress()->create();
        $meetings = [
            'near' => Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => now()->addDays(5)]),
            'completed' => Meeting::factory()->completed()->forCoach($coach)->create(['scheduled_at' => now()->subDays(3)]),
            'canceled' => Meeting::factory()->canceled()->forCoach($coach)->create(['scheduled_at' => now()->addDays(2)]),
        ];
        Meeting::factory()->reserved()->create(['scheduled_at' => now()->addDays(3)]);

        // Act
        $result = app(IndexAsCoachAction::class)($coach, $filter, null, null);

        // Assert
        $this->assertSame(
            array_map(fn (string $key) => $meetings[$key]->id, $expected),
            $result->pluck('id')->all(),
        );
        $this->assertTrue($result->first()->relationLoaded('student'));
        $this->assertTrue($result->first()->enrollment->relationLoaded('certification'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function filterProvider(): array
    {
        return [
            '今後の予約は近い順' => ['upcoming', ['near', 'far']],
            '過去は新しい順' => ['past', ['canceled', 'completed']],
            'すべては新しい順' => ['all', ['far', 'canceled', 'near', 'completed']],
        ];
    }

    public function test_narrows_by_student_and_enrollment(): void
    {
        // Arrange: 同じ受講生の 2 つの受講登録と、別の受講生の面談
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        [$first, $second] = Enrollment::factory()->count(2)->for($student, 'user')->learning()->create()->all();
        $firstMeeting = Meeting::factory()->reserved()->forCoach($coach)->forEnrollment($first)->create(['scheduled_at' => now()->addDay()]);
        $secondMeeting = Meeting::factory()->reserved()->forCoach($coach)->forEnrollment($second)->create(['scheduled_at' => now()->addDays(2)]);
        Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => now()->addDays(3)]);
        $action = app(IndexAsCoachAction::class);

        // Act & Assert
        $this->assertSame(
            [$firstMeeting->id, $secondMeeting->id],
            $action($coach, 'upcoming', $student->id, null)->pluck('id')->all(),
        );
        $this->assertSame(
            [$secondMeeting->id],
            $action($coach, 'upcoming', null, $second->id)->pluck('id')->all(),
        );
    }
}
