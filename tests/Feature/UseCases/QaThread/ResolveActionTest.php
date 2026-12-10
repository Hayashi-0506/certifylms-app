<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Exceptions\QaBoard\QaThreadInvalidTransitionException;
use App\Models\QaThread;
use App\UseCases\QaThread\ResolveAction;
use App\UseCases\QaThread\UnresolveAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 解決状態の遷移(Open ⇄ Resolved)と不正遷移ガードを検証する。
 */
class ResolveActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolve_sets_status_and_resolved_at(): void
    {
        $this->travelTo(now()->startOfMinute());
        $thread = QaThread::factory()->open()->create();

        $result = app(ResolveAction::class)($thread);

        $this->assertSame(QaThreadStatus::Resolved, $result->status);
        $this->assertTrue($result->resolved_at->equalTo(now()));
    }

    public function test_resolve_rejects_already_resolved(): void
    {
        $thread = QaThread::factory()->resolved()->create();

        $this->expectException(QaThreadInvalidTransitionException::class);

        app(ResolveAction::class)($thread);
    }

    public function test_unresolve_clears_resolved_at(): void
    {
        $thread = QaThread::factory()->resolved()->create();

        $result = app(UnresolveAction::class)($thread);

        $this->assertSame(QaThreadStatus::Open, $result->status);
        $this->assertNull($result->resolved_at);
    }

    public function test_unresolve_rejects_open_thread(): void
    {
        $thread = QaThread::factory()->open()->create();

        $this->expectException(QaThreadInvalidTransitionException::class);

        app(UnresolveAction::class)($thread);
    }
}
