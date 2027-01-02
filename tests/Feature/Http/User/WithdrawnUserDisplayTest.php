<?php

declare(strict_types=1);

namespace Tests\Feature\Http\User;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\User\WithdrawAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 受講生・コーチが退会しても、相手方や管理者の画面が 500 にならず、氏名を表示できることを検証する。
 */
class WithdrawnUserDisplayTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    private User $student;

    private User $coach;

    private User $admin;

    private Enrollment $enrollment;

    private Meeting $meeting;

    private ChatRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->inProgress()->create();
        $this->student = User::factory()->student()->inProgress()->create(['name' => '退会 花子']);
        $this->coach = User::factory()->coach()->inProgress()->create(['name' => '担当 太郎']);
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($this->coach, $certification, $this->admin);
        $this->enrollment = Enrollment::factory()->for($this->student)->for($certification)->learning()
            ->create(['exam_date' => now()->addMonth()]);
        $this->meeting = Meeting::factory()->forEnrollment($this->enrollment)->forCoach($this->coach)->forStudent($this->student)
            ->reserved()->create(['scheduled_at' => now()->addDay()->startOfHour()]);
        $this->room = ChatRoom::factory()->for($this->enrollment)->create(['last_message_at' => now()]);
        ChatMember::factory()->for($this->room, 'chatRoom')->for($this->student)->create();
        ChatMember::factory()->for($this->room, 'chatRoom')->for($this->coach)->create();
    }

    public function test_coach_screens_show_withdrawn_student(): void
    {
        $this->withdraw($this->student);

        $urls = [
            route('coach.meetings.index'),
            route('meetings.show', $this->meeting),
            route('chat.show', $this->room),
            route('enrollments.index'),
            route('enrollments.show', $this->enrollment),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->coach)->get($url)->assertOk()->assertSee('退会 花子');
        }
    }

    public function test_coach_dashboard_opens_without_listing_withdrawn_student(): void
    {
        $active = Enrollment::factory()->for($this->enrollment->certification)->learning()->create();
        $this->withdraw($this->student);

        $this->actingAs($this->coach)->get(route('dashboard.index'))
            ->assertOk()
            ->assertViewHas('viewModel', fn ($viewModel): bool => $viewModel->assignedEnrollments->modelKeys() === [$active->id])
            ->assertSee($active->user->name);
    }

    public function test_student_screens_show_withdrawn_coach(): void
    {
        $this->withdraw($this->coach);

        foreach ([route('meetings.index'), route('meetings.show', $this->meeting), route('dashboard.index')] as $url) {
            $this->actingAs($this->student)->get($url)->assertOk();
        }
    }

    public function test_admin_can_open_chat_room_and_fail_enrollment_of_withdrawn_student(): void
    {
        $this->withdraw($this->student);

        $this->actingAs($this->admin)->get(route('admin.chat-rooms.show', $this->room))->assertOk()->assertSee('退会 花子');
        $this->actingAs($this->admin)
            ->post(route('admin.enrollments.fail', $this->enrollment), ['reason' => '退会のため'])
            ->assertRedirect();

        $this->assertSame(EnrollmentStatus::Failed, $this->enrollment->refresh()->status);
    }

    private function withdraw(User $user): void
    {
        app(WithdrawAction::class)($user, $this->admin);
    }
}
