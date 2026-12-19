<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\AnnouncementTargetType;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\AnnouncementRecipientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AnnouncementRecipientService: 配信対象タイプごとに、受講中の受講生だけが対象になることを検証する。
 */
class AnnouncementRecipientServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_students_excludes_other_roles_and_inactive_users(): void
    {
        $students = User::factory()->student()->inProgress()->count(2)->create();
        User::factory()->student()->invited()->create();
        User::factory()->student()->graduated()->create();
        User::factory()->student()->withdrawn()->create()->delete();
        User::factory()->coach()->inProgress()->create();
        User::factory()->admin()->inProgress()->create();

        $recipients = app(AnnouncementRecipientService::class)->resolve(AnnouncementTargetType::AllStudents);

        $this->assertEqualsCanonicalizing($students->pluck('id')->all(), $recipients->pluck('id')->all());
    }

    public function test_certification_includes_only_learning_enrollments_once_per_student(): void
    {
        $certification = Certification::factory()->published()->create();
        $learning = Enrollment::factory()->learning()->create(['certification_id' => $certification->id]);
        Enrollment::factory()->passed()->create(['certification_id' => $certification->id]);
        Enrollment::factory()->failed()->create(['certification_id' => $certification->id]);
        Enrollment::factory()->learning()->create(['certification_id' => $certification->id])->delete();
        Enrollment::factory()->learning()->create(['user_id' => $learning->user_id]);

        $recipients = app(AnnouncementRecipientService::class)->resolve(AnnouncementTargetType::Certification, $certification->id);

        $this->assertSame([$learning->user_id], $recipients->pluck('id')->all());
    }

    public function test_user_returns_only_the_selected_in_progress_student(): void
    {
        $target = User::factory()->student()->inProgress()->create();
        User::factory()->student()->inProgress()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $service = app(AnnouncementRecipientService::class);

        $this->assertSame([$target->id], $service->resolve(AnnouncementTargetType::User, userId: $target->id)->pluck('id')->all());
        $this->assertTrue($service->resolve(AnnouncementTargetType::User, userId: $graduated->id)->isEmpty());
    }
}
