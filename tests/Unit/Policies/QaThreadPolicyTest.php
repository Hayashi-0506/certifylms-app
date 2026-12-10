<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Policies\QaReplyPolicy;
use App\Policies\QaThreadPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QaThreadPolicy / QaReplyPolicy の ability × Role × 資格状態 × 投稿者本人 の検証。
 */
class QaThreadPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_matrix(): void
    {
        // Arrange
        $policy = new QaThreadPolicy;
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $published = Certification::factory()->published()->create();
        $archived = Certification::factory()->archived()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $published->id, 'user_id' => $coach->id]);
        CertificationCoachAssignment::factory()->create(['certification_id' => $archived->id, 'user_id' => $coach->id]);
        $publishedThread = QaThread::factory()->forCertification($published)->create();
        $archivedThread = QaThread::factory()->forCertification($archived)->create();
        $unassignedThread = QaThread::factory()->create();

        // Act / Assert
        $this->assertTrue($policy->view($admin, $archivedThread));
        $this->assertTrue($policy->view($student, $publishedThread));
        $this->assertTrue($policy->view($student, $unassignedThread));
        $this->assertFalse($policy->view($student, $archivedThread));
        $this->assertTrue($policy->view($coach, $publishedThread));
        $this->assertFalse($policy->view($coach, $unassignedThread));
        $this->assertFalse($policy->view($coach, $archivedThread));
    }

    public function test_only_student_can_create(): void
    {
        $policy = new QaThreadPolicy;

        $this->assertTrue($policy->create(User::factory()->student()->create()));
        $this->assertFalse($policy->create(User::factory()->coach()->create()));
        $this->assertFalse($policy->create(User::factory()->admin()->create()));
    }

    public function test_update_resolve_are_author_only_and_not_for_admin(): void
    {
        $policy = new QaThreadPolicy;
        $author = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $thread = QaThread::factory()->byUser($author)->create();

        foreach (['update', 'resolve', 'unresolve'] as $ability) {
            $this->assertTrue($policy->{$ability}($author, $thread), $ability);
            $this->assertFalse($policy->{$ability}($other, $thread), $ability);
            $this->assertFalse($policy->{$ability}($admin, $thread), $ability);
        }
    }

    public function test_author_loses_access_when_certification_is_unpublished(): void
    {
        $policy = new QaThreadPolicy;
        $author = User::factory()->student()->create();
        $thread = QaThread::factory()->byUser($author)->forCertification(Certification::factory()->archived()->create())->create();

        $this->assertFalse($policy->update($author, $thread));
        $this->assertFalse($policy->delete($author, $thread));
    }

    public function test_delete_requires_no_replies_for_author_but_not_for_admin(): void
    {
        $policy = new QaThreadPolicy;
        $author = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $thread = QaThread::factory()->byUser($author)->create();

        $this->assertTrue($policy->delete($author, $thread));

        QaReply::factory()->forThread($thread)->create();
        $thread = $thread->fresh();

        $this->assertFalse($policy->delete($author, $thread));
        $this->assertFalse($policy->delete($author, $thread->loadCount('replies')));
        $this->assertTrue($policy->delete($admin, $thread));
    }

    public function test_reply_create_matrix(): void
    {
        $policy = new QaReplyPolicy(new QaThreadPolicy);
        $cert = Certification::factory()->published()->create();
        $assignedCoach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $assignedCoach->id]);
        $thread = QaThread::factory()->forCertification($cert)->create();

        $this->assertTrue($policy->create(User::factory()->student()->create(), $thread));
        $this->assertTrue($policy->create($assignedCoach, $thread));
        $this->assertFalse($policy->create(User::factory()->coach()->create(), $thread));
        $this->assertFalse($policy->create(User::factory()->admin()->create(), $thread));
    }

    public function test_reply_update_is_author_only_and_delete_allows_admin(): void
    {
        $policy = new QaReplyPolicy(new QaThreadPolicy);
        $author = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $reply = QaReply::factory()->byUser($author)->create();

        $this->assertTrue($policy->update($author, $reply));
        $this->assertTrue($policy->delete($author, $reply));
        $this->assertFalse($policy->update($admin, $reply));
        $this->assertTrue($policy->delete($admin, $reply));
        $this->assertFalse($policy->update(User::factory()->student()->create(), $reply));
    }
}
