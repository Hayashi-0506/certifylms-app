<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QaThread のリレーション・scope・物理削除時の回答の連鎖削除を検証する。
 */
class QaThreadTest extends TestCase
{
    use RefreshDatabase;

    public function test_relations(): void
    {
        $thread = QaThread::factory()->create();
        QaReply::factory()->forThread($thread)->count(2)->create();

        $this->assertInstanceOf(Certification::class, $thread->certification);
        $this->assertInstanceOf(User::class, $thread->user);
        $this->assertCount(2, $thread->replies);
        $this->assertSame($thread->id, $thread->replies->first()->thread->id);
    }

    public function test_visible_to_scope_by_role(): void
    {
        $published = Certification::factory()->published()->create();
        $archived = Certification::factory()->archived()->create();
        $coach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $published->id, 'user_id' => $coach->id]);
        $a = QaThread::factory()->forCertification($published)->create();
        $b = QaThread::factory()->forCertification($archived)->create();
        $c = QaThread::factory()->create();

        $ids = fn (User $u) => QaThread::query()->visibleTo($u)->pluck('id')->sort()->values()->all();

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $ids(User::factory()->admin()->create()));
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $ids(User::factory()->student()->create()));
        $this->assertEqualsCanonicalizing([$a->id], $ids($coach));
    }

    public function test_status_scope(): void
    {
        $open = QaThread::factory()->open()->create();
        QaThread::factory()->resolved()->create();

        $this->assertSame([$open->id], QaThread::query()->status(QaThreadStatus::Open)->pluck('id')->all());
        $this->assertSame(2, QaThread::query()->status(null)->count());
    }

    public function test_thread_with_replies_cannot_be_deleted_by_foreign_key(): void
    {
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->forThread($thread)->create();

        try {
            $thread->delete();
            $this->fail('回答が付いたスレッドの削除は FK(restrictOnDelete)で拒否されるべきです。');
        } catch (QueryException) {
            // 期待どおり
        }

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);
    }

    public function test_keyword_scope_matches_reply_body(): void
    {
        $thread = QaThread::factory()->create(['title' => 'タイトル', 'body' => '本文']);
        QaReply::factory()->forThread($thread)->create(['body' => '稼働率 100% の回答']);
        QaThread::factory()->create(['title' => '別', 'body' => '別']);

        $this->assertSame([$thread->id], QaThread::query()->keyword('100%')->pluck('id')->all());
    }
}
