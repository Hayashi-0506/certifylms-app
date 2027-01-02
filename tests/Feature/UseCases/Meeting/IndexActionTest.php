<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MeetingTestHelpers;
use Tests\TestCase;

class IndexActionTest extends TestCase
{
    use MeetingTestHelpers;
    use RefreshDatabase;

    /**
     * @param list<string> $expected 一覧に出る面談(表示順)
     */
    #[DataProvider('filterProvider')]
    public function test_lists_meetings_of_student_by_filter(string $filter, array $expected): void
    {
        // Arrange: 本人の面談 4 件と、他の受講生の面談 1 件
        $student = User::factory()->student()->inProgress()->create();
        $meetings = [
            'near' => Meeting::factory()->reserved()->forStudent($student)->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->reserved()->forStudent($student)->create(['scheduled_at' => now()->addDays(5)]),
            'completed' => Meeting::factory()->completed()->forStudent($student)->create(['scheduled_at' => now()->subDays(3)]),
            'canceled' => Meeting::factory()->canceled()->forStudent($student)->create(['scheduled_at' => now()->addDays(2)]),
        ];
        Meeting::factory()->reserved()->create(['scheduled_at' => now()->addDays(3)]);

        // Act
        $result = app(IndexAction::class)($student, $filter);

        // Assert
        $this->assertSame(
            array_map(fn (string $key) => $meetings[$key]->id, $expected),
            $result['meetings']->pluck('id')->all(),
        );
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function filterProvider(): array
    {
        return [
            '今後の予約' => ['upcoming', ['far', 'near']],
            '過去(キャンセル済・完了済)' => ['past', ['canceled', 'completed']],
            'すべて' => ['all', ['far', 'canceled', 'near', 'completed']],
        ];
    }

    public function test_loads_relations_and_paginates_by_20(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 21) as $day) {
            Meeting::factory()->reserved()->forStudent($student)->create(['scheduled_at' => now()->addDays($day)]);
        }

        $meetings = app(IndexAction::class)($student, 'upcoming')['meetings'];

        $this->assertCount(20, $meetings);
        $this->assertSame(21, $meetings->total());
        $this->assertTrue($meetings->first()->relationLoaded('coach'));
        $this->assertTrue($meetings->first()->relationLoaded('enrollment'));
        $this->assertTrue($meetings->first()->enrollment->relationLoaded('certification'));
    }

    public function test_returns_remaining_quota(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $this->reservedMeeting($student, User::factory()->coach()->create());

        $this->assertSame(2, app(IndexAction::class)($student, 'upcoming')['meetingsRemaining']);
    }
}
