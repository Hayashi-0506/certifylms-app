<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\UseCases\Meeting\ShowAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_loads_relations_for_detail_page(): void
    {
        $id = Meeting::factory()->completed()->create()->id;
        MeetingMemo::query()->create(['meeting_id' => $id, 'body' => '次回は過去問を解く']);

        $result = app(ShowAction::class)(Meeting::query()->findOrFail($id));

        $this->assertSame($id, $result->id);
        foreach (['enrollment', 'coach', 'student', 'canceledBy', 'meetingMemo'] as $relation) {
            $this->assertTrue($result->relationLoaded($relation), $relation);
        }
        $this->assertTrue($result->enrollment->relationLoaded('certification'));
        $this->assertSame('次回は過去問を解く', $result->meetingMemo->body);
    }
}
