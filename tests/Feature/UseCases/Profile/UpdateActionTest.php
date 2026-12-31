<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Profile;

use App\Models\User;
use App\UseCases\Profile\UpdateAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_updates_name_and_bio(): void
    {
        $user = User::factory()->student()->create(['name' => '旧', 'bio' => '旧自己紹介']);

        $result = (new UpdateAction)($user, ['name' => '新', 'bio' => '新自己紹介']);

        $this->assertSame('新', $result->name);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => '新', 'bio' => '新自己紹介']);
    }

    public function test_bio_becomes_null_when_omitted(): void
    {
        $user = User::factory()->student()->create(['bio' => '旧自己紹介']);

        (new UpdateAction)($user, ['name' => $user->name]);

        $this->assertNull($user->fresh()->bio);
    }

    public function test_coach_meeting_url_is_updated(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/old']);

        (new UpdateAction)($coach, ['name' => $coach->name, 'meeting_url' => 'https://meet.google.com/new']);

        $this->assertSame('https://meet.google.com/new', $coach->fresh()->meeting_url);
    }

    public function test_coach_meeting_url_is_cleared_when_null(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/old']);

        (new UpdateAction)($coach, ['name' => $coach->name, 'meeting_url' => null]);

        $this->assertNull($coach->fresh()->meeting_url);
    }

    public function test_meeting_url_is_ignored_for_non_coach_even_if_passed(): void
    {
        $student = User::factory()->student()->create(['meeting_url' => null]);

        (new UpdateAction)($student, ['name' => $student->name, 'meeting_url' => 'https://meet.google.com/x']);

        $this->assertNull($student->fresh()->meeting_url);
    }

    public function test_coach_meeting_url_is_kept_when_key_is_absent(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.google.com/keep']);

        (new UpdateAction)($coach, ['name' => '名前だけ変更']);

        $this->assertSame('https://meet.google.com/keep', $coach->fresh()->meeting_url);
    }
}
