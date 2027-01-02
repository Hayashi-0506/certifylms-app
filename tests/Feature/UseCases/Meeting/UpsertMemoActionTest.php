<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\UseCases\Meeting\UpsertMemoAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpsertMemoActionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('writableStateProvider')]
    public function test_creates_memo(string $state): void
    {
        $meeting = Meeting::factory()->{$state}()->create();

        $memo = app(UpsertMemoAction::class)($meeting, '初回面談メモ');

        $this->assertSame($meeting->id, $memo->meeting_id);
        $this->assertDatabaseHas('meeting_memos', ['meeting_id' => $meeting->id, 'body' => '初回面談メモ']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writableStateProvider(): array
    {
        return [
            '予約済' => ['reserved'],
            '完了済' => ['completed'],
        ];
    }

    public function test_overwrites_existing_memo(): void
    {
        $meeting = Meeting::factory()->completed()->create();
        $action = app(UpsertMemoAction::class);

        $first = $action($meeting, '初回面談メモ');
        $second = $action($meeting, '書き直したメモ');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('meeting_memos', 1);
        $this->assertDatabaseHas('meeting_memos', ['meeting_id' => $meeting->id, 'body' => '書き直したメモ']);
    }

    public function test_rejects_canceled_meeting(): void
    {
        $meeting = Meeting::factory()->canceled()->create();

        try {
            app(UpsertMemoAction::class)($meeting, 'メモ');
            $this->fail('キャンセル済の面談にメモを残せてしまった');
        } catch (MeetingStatusTransitionException $e) {
            $this->assertSame('キャンセル済の面談にはメモを残せません。', $e->getMessage());
        }

        $this->assertDatabaseCount('meeting_memos', 0);
    }
}
