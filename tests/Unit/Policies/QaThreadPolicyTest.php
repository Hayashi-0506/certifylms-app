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
        $this->assertTrue($policy->view($admin, $archivedThread)->allowed());
        $this->assertTrue($policy->view($student, $publishedThread)->allowed());
        $this->assertTrue($policy->view($student, $unassignedThread)->allowed());
        $this->assertTrue($policy->view($coach, $publishedThread)->allowed());

        // 公開停止中の資格は受講生・コーチとも 404(資格自体が見えない扱い)、コーチの担当外資格は 403
        $this->assertSame(404, $policy->view($student, $archivedThread)->status());
        $this->assertSame(404, $policy->view($coach, $archivedThread)->status());
        $this->assertTrue($policy->view($coach, $unassignedThread)->denied());
        $this->assertNull($policy->view($coach, $unassignedThread)->status());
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
            $this->assertTrue($policy->{$ability}($author, $thread)->allowed(), $ability);
            $this->assertTrue($policy->{$ability}($other, $thread)->denied(), $ability);
            $this->assertTrue($policy->{$ability}($admin, $thread)->denied(), $ability);
        }
    }

    public function test_author_loses_access_when_certification_is_unpublished(): void
    {
        $policy = new QaThreadPolicy;
        $author = User::factory()->student()->create();
        $thread = QaThread::factory()->byUser($author)->forCertification(Certification::factory()->archived()->create())->create();

        $this->assertSame(404, $policy->update($author, $thread)->status());
        $this->assertSame(404, $policy->delete($author, $thread)->status());
    }

    public function test_delete_permission_does_not_depend_on_replies(): void
    {
        // 権限(投稿者本人か)だけを判定し、回答の有無(状態)は QaThread\DestroyAction が 409 で判定する
        $policy = new QaThreadPolicy;
        $author = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $thread = QaThread::factory()->byUser($author)->create();
        QaReply::factory()->forThread($thread)->create();
        $thread = $thread->fresh();

        $this->assertTrue($policy->delete($author, $thread)->allowed());
        $this->assertTrue($policy->delete($admin, $thread)->allowed());
        $this->assertTrue($policy->delete($other, $thread)->denied());
    }

    public function test_reply_create_matrix(): void
    {
        $policy = new QaReplyPolicy(new QaThreadPolicy);
        $cert = Certification::factory()->published()->create();
        $assignedCoach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $assignedCoach->id]);
        $thread = QaThread::factory()->forCertification($cert)->create();

        $this->assertTrue($policy->create(User::factory()->student()->create(), $thread)->allowed());
        $this->assertTrue($policy->create($assignedCoach, $thread)->allowed());
        $this->assertTrue($policy->create(User::factory()->coach()->create(), $thread)->denied());
        $this->assertTrue($policy->create(User::factory()->admin()->create(), $thread)->denied());
    }

    public function test_reply_update_is_author_only_and_delete_allows_admin(): void
    {
        $policy = new QaReplyPolicy(new QaThreadPolicy);
        $author = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $reply = QaReply::factory()->byUser($author)->create();

        $this->assertTrue($policy->update($author, $reply)->allowed());
        $this->assertTrue($policy->delete($author, $reply)->allowed());
        $this->assertTrue($policy->update($admin, $reply)->denied());
        $this->assertTrue($policy->delete($admin, $reply)->allowed());
        $this->assertTrue($policy->update(User::factory()->student()->create(), $reply)->denied());
    }
}
