<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Chat;

use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /chat-rooms/{room}` の詳細画面と、viewer 個人別 `last_read_at` 更新を検証する。
 */
class ShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_member_can_open_room_and_only_own_last_read_at_updates(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coachA = User::factory()->coach()->inProgress()->create();
        $coachB = User::factory()->coach()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);
        $coachAMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $coachA->id,
            'last_read_at' => null,
        ]);
        $coachBMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $coachB->id,
            'last_read_at' => null,
        ]);

        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
        ]);

        $this->actingAs($coachA)->get(route('chat.show', $room))->assertOk();

        $this->assertNotNull($coachAMember->fresh()->last_read_at);
        $this->assertNull($coachBMember->fresh()->last_read_at, '他コーチの last_read_at は影響を受けてはならない');
    }

    public function test_non_member_cannot_view_room(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $stranger = User::factory()->student()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);

        $this->actingAs($stranger)->get(route('chat.show', $room))->assertForbidden();
    }

    public function test_rooms_pane_renders_unread_badge_for_room_with_unread_messages(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollmentCurrent = Enrollment::factory()->for($student)->create();
        $roomCurrent = ChatRoom::factory()->for($enrollmentCurrent)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomCurrent->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);

        $enrollmentOther = Enrollment::factory()->for($student)->create();
        $roomOther = ChatRoom::factory()->for($enrollmentOther)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomOther->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        ChatMessage::factory()->create(['chat_room_id' => $roomOther->id, 'sender_user_id' => $coach->id]);
        ChatMessage::factory()->create(['chat_room_id' => $roomOther->id, 'sender_user_id' => $coach->id]);

        $response = $this->actingAs($student)->get(route('chat.show', $roomCurrent));

        $response->assertOk();
        $response->assertSee('aria-label="未読 2 件"', false);
    }

    public function test_unread_badges_are_hidden_when_only_own_messages_are_after_last_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $enrollmentCurrent = Enrollment::factory()->for($student)->create();
        $roomCurrent = ChatRoom::factory()->for($enrollmentCurrent)->create();
        ChatMember::factory()->create(['chat_room_id' => $roomCurrent->id, 'user_id' => $student->id]);

        $enrollmentOther = Enrollment::factory()->for($student)->create();
        $roomOther = ChatRoom::factory()->for($enrollmentOther)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomOther->id,
            'user_id' => $student->id,
            'last_read_at' => now()->subHour(),
        ]);
        ChatMessage::factory()->count(2)->create(['chat_room_id' => $roomOther->id, 'sender_user_id' => $student->id]);

        $response = $this->actingAs($student)->get(route('chat.show', $roomCurrent));

        $response->assertOk();
        $response->assertViewHas('navRoomUnreadCounts', fn (array $counts): bool => $counts[$roomOther->id] === 0);
        $response->assertDontSee('aria-label="未読', false);
    }

    public function test_admin_can_view_via_admin_route_without_updating_last_read_at(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        $studentMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        $coachMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
            'last_read_at' => null,
        ]);

        $this->actingAs($admin)->get(route('admin.chat-rooms.show', $room))->assertOk();

        $this->assertNull($studentMember->fresh()->last_read_at);
        $this->assertNull($coachMember->fresh()->last_read_at);
    }

    public function test_opening_a_room_does_not_change_the_order_of_rooms_pane(): void
    {
        // 最終メッセージの時刻も作成時刻も同じルームを 3 つ並べる(開発用の初期データと同じ状態)
        $student = User::factory()->student()->inProgress()->create();
        $at = now()->subHours(2)->startOfSecond();

        $rooms = collect(range(1, 3))->map(function () use ($student, $at): ChatRoom {
            $room = ChatRoom::factory()
                ->for(Enrollment::factory()->for($student))
                ->create(['last_message_at' => $at, 'created_at' => $at]);
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $student->id,
                'last_read_at' => null,
            ]);

            return $room;
        })->sortBy('id')->values();
        $expected = $rooms->pluck('id')->all();

        // どのルームを開いても、左の一覧の並びは変わらない
        foreach ([1, 2, 0, 1] as $index) {
            $this->travel(1)->minutes();

            $response = $this->actingAs($student)->get(route('chat.show', $rooms[$index]))->assertOk();

            $this->assertSame($expected, $response->viewData('navRooms')->pluck('id')->all());
        }
    }
}
