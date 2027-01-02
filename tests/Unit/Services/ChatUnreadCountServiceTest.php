<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChatUnreadCountServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_count_in_room_excludes_own_and_pre_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);

        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
        ]);

        $count = app(ChatUnreadCountService::class)->messageCountInRoom($room, $student);

        $this->assertSame(2, $count);
    }

    public function test_room_count_for_user_counts_only_rooms_with_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollmentA = Enrollment::factory()->for($student)->create();
        $roomA = ChatRoom::factory()->for($enrollmentA)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomA->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $roomA->id,
            'sender_user_id' => $coach->id,
        ]);

        $enrollmentB = Enrollment::factory()->for($student)->create();
        $roomB = ChatRoom::factory()->for($enrollmentB)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomB->id,
            'user_id' => $student->id,
            'last_read_at' => now(),
        ]);

        $count = app(ChatUnreadCountService::class)->roomCountForUser($student);

        $this->assertSame(1, $count);
    }

    public function test_message_counts_by_room_returns_keyed_array_with_own_and_pre_read_excluded(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollmentA = Enrollment::factory()->for($student)->create();
        $roomA = ChatRoom::factory()->for($enrollmentA)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomA->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        // roomA に未読 2 件 + 自分送信 1 件
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $coach->id]);
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $coach->id]);
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $student->id]);

        $enrollmentB = Enrollment::factory()->for($student)->create();
        $roomB = ChatRoom::factory()->for($enrollmentB)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomB->id,
            'user_id' => $student->id,
            'last_read_at' => now(),
        ]);
        // roomB は last_read_at = now() なので、それより前のメッセージは既読扱い
        ChatMessage::factory()->create([
            'chat_room_id' => $roomB->id,
            'sender_user_id' => $coach->id,
            'created_at' => now()->subMinutes(5),
        ]);

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([$roomA, $roomB]),
            $student,
        );

        $this->assertSame(2, $counts[$roomA->id]);
        $this->assertSame(0, $counts[$roomB->id]);
    }

    public function test_message_counts_by_room_returns_zero_for_non_member_room(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        // student は ChatMember として参加していない
        ChatMessage::factory()->create(['chat_room_id' => $room->id, 'sender_user_id' => $coach->id]);

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([$room]),
            $student,
        );

        $this->assertSame(0, $counts[$room->id]);
    }

    public function test_message_counts_by_room_returns_empty_array_for_empty_input(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([]),
            $student,
        );

        $this->assertSame([], $counts);
    }

    #[DataProvider('ownMessagesAfterLastReadProvider')]
    public function test_own_messages_after_last_read_are_not_counted(string $viewerRole, int $unreadFromPartner): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        [$viewer, $partner] = $viewerRole === 'student' ? [$student, $coach] : [$coach, $student];

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $viewer->id,
            'last_read_at' => now()->subHour(),
        ]);

        // 既読済みの相手の発言 1 件 + 最終既読より後の自分の発言 2 件
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $partner->id,
            'created_at' => now()->subHours(2),
        ]);
        ChatMessage::factory()->count(2)->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $viewer->id,
            'created_at' => now()->subMinutes(30),
        ]);
        // 最終既読より後の相手の発言
        ChatMessage::factory()->count($unreadFromPartner)->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $partner->id,
            'created_at' => now()->subMinutes(10),
        ]);

        $service = app(ChatUnreadCountService::class);

        $this->assertSame($unreadFromPartner, $service->messageCountInRoom($room, $viewer));
        $this->assertSame(
            [$room->id => $unreadFromPartner],
            $service->messageCountsByRoomForUser(collect([$room]), $viewer),
        );
        $this->assertSame($unreadFromPartner > 0 ? 1 : 0, $service->roomCountForUser($viewer));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function ownMessagesAfterLastReadProvider(): array
    {
        return [
            '受講生: 相手からの新着なし' => ['student', 0],
            '受講生: 相手からの新着 1 件' => ['student', 1],
            'コーチ: 相手からの新着なし' => ['coach', 0],
            'コーチ: 相手からの新着 1 件' => ['coach', 1],
        ];
    }
}
