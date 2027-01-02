<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Enrollment;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Enrollment\DestroyAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 受講解除(SoftDelete)した資格の面談・chat が残っていても、各画面が 500 にならないことを検証する。
 */
class UnenrolledRecordsDisplayTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function screens(): array
    {
        return [
            '受講生の面談一覧' => ['student', 'meetings.index', false],
            '受講生の面談詳細' => ['student', 'meetings.show', true],
            '受講生の chat 一覧' => ['student', 'chat.index', false],
            '受講生の chat 詳細' => ['student', 'chat.show', true],
            '受講生のダッシュボード' => ['student', 'dashboard.index', false],
            'コーチの面談一覧' => ['coach', 'coach.meetings.index', false],
            'コーチの面談詳細' => ['coach', 'meetings.show', true],
            'コーチの chat 一覧' => ['coach', 'coach.chat.index', false],
            'コーチの chat 詳細' => ['coach', 'chat.show', true],
            'コーチのダッシュボード' => ['coach', 'dashboard.index', false],
            '管理者の chat 一覧' => ['admin', 'admin.chat-rooms.index', false],
            '管理者の chat 詳細' => ['admin', 'admin.chat-rooms.show', true],
        ];
    }

    #[DataProvider('screens')]
    public function test_screen_opens_after_unenroll(string $role, string $routeName, bool $needsId): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create(['name' => '解除した資格']);
        $this->assignCoach($coach, $certification, $admin);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $meeting = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->forStudent($student)
            ->reserved()->create(['scheduled_at' => now()->addDay()->startOfHour()]);
        $room = ChatRoom::factory()->for($enrollment)->create(['last_message_at' => now()]);
        foreach ([$student, $coach] as $member) {
            ChatMember::factory()->for($room, 'chatRoom')->for($member)->create();
        }
        $this->app->make(DestroyAction::class)($enrollment);

        $parameters = $needsId ? [str_contains($routeName, 'meetings') ? $meeting : $room] : [];
        $response = $this->actingAs(compact('admin', 'student', 'coach')[$role])
            ->followingRedirects()
            ->get(route($routeName, $parameters));

        $response->assertOk();
        if ($routeName !== 'dashboard.index') {
            $response->assertSee('解除した資格');
        }
    }
}
