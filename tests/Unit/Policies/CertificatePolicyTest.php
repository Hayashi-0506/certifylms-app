<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Policies\CertificatePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CertificateTestHelpers;
use Tests\TestCase;

class CertificatePolicyTest extends TestCase
{
    use CertificateTestHelpers;
    use RefreshDatabase;

    private CertificatePolicy $policy;

    private Certification $certification;

    private User $owner;

    private Certificate $certificate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new CertificatePolicy;
        $this->certification = Certification::factory()->published()->create();
        $this->owner = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($this->owner)->for($this->certification)->passed()->create();
        $this->certificate = Certificate::factory()->forEnrollment($enrollment)->create();
    }

    public function test_admin_can_download_any_certificate(): void
    {
        $this->assertTrue($this->policy->download(User::factory()->admin()->create(), $this->certificate));
    }

    public function test_owner_student_can_download(): void
    {
        $this->assertTrue($this->policy->download($this->owner, $this->certificate));
    }

    public function test_graduated_owner_student_can_download(): void
    {
        $this->owner->update(['status' => 'graduated']);

        $this->assertTrue($this->policy->download($this->owner->fresh(), $this->certificate));
    }

    public function test_other_student_cannot_download(): void
    {
        $this->assertFalse($this->policy->download(User::factory()->student()->create(), $this->certificate));
    }

    public function test_assigned_coach_can_download(): void
    {
        $coach = User::factory()->coach()->create();
        $this->attachCoach($this->certification, $coach);

        $this->assertTrue($this->policy->download($coach, $this->certificate));
    }

    public function test_unassigned_coach_cannot_download(): void
    {
        $coach = User::factory()->coach()->create();
        $this->attachCoach(Certification::factory()->published()->create(), $coach);

        $this->assertFalse($this->policy->download($coach, $this->certificate));
    }

    public function test_coach_with_ended_assignment_cannot_download(): void
    {
        $coach = User::factory()->coach()->create();
        $this->attachCoach($this->certification, $coach, now()->subDay());

        $this->assertFalse($this->policy->download($coach, $this->certificate));
    }
}
