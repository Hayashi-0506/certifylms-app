<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AdminAnnouncement;

use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 配信履歴の一覧(新しい順・対象名・配信件数・配信者)、詳細、配信フォームの選択肢を検証する。
 */
class IndexShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_announcements_newest_first_with_target_and_sender(): void
    {
        $admin = User::factory()->admin()->create(['name' => '運営 太郎']);
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
        $student = User::factory()->student()->create(['name' => '受講 花子']);

        Announcement::factory()->createdBy($admin)->create(['title' => '古いお知らせ', 'dispatched_at' => now()->subDays(3), 'dispatched_count' => 12]);
        Announcement::factory()->createdBy($admin)->forCertification($certification)->create(['title' => '資格のお知らせ', 'dispatched_at' => now()->subDay(), 'dispatched_count' => 4]);
        Announcement::factory()->createdBy($admin)->forUser($student)->create(['title' => '個別のお知らせ', 'dispatched_at' => now(), 'dispatched_count' => 1]);

        $this->actingAs($admin)
            ->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSeeInOrder(['個別のお知らせ', '資格のお知らせ', '古いお知らせ'])
            ->assertSee('全受講生')
            ->assertSee('資格指定')
            ->assertSee('ユーザー指定')
            ->assertSee('基本情報技術者試験')
            ->assertSee('受講 花子')
            ->assertSee('運営 太郎');
    }

    public function test_index_does_not_issue_n_plus_one_queries(): void
    {
        $admin = User::factory()->admin()->create();
        Announcement::factory()->createdBy($admin)->forUser(User::factory()->student()->create())->create();
        Announcement::factory()->createdBy($admin)->forCertification(Certification::factory()->published()->create())->create();

        // 初回リクエストだけクエリ数が異なることがあるため、1 回空打ちしてから計測する
        $this->actingAs($admin)->get(route('admin.announcements.index'))->assertOk();
        $baseline = $this->countQueries(fn () => $this->actingAs($admin)->get(route('admin.announcements.index'))->assertOk());

        Announcement::factory()->count(5)->forUser(User::factory()->student()->create())->create();
        Announcement::factory()->count(5)->forCertification(Certification::factory()->published()->create())->create();
        $after = $this->countQueries(fn () => $this->actingAs($admin)->get(route('admin.announcements.index'))->assertOk());

        $this->assertSame($baseline, $after);
    }

    public function test_index_shows_empty_state(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSee('まだ配信履歴がありません');
    }

    public function test_show_displays_meta_and_full_body(): void
    {
        $admin = User::factory()->admin()->create(['name' => '運営 太郎']);
        $announcement = Announcement::factory()->createdBy($admin)->create([
            'title' => 'メンテナンスのお知らせ',
            'body' => "1 行目\n<script>alert(1)</script>",
            'dispatched_count' => 7,
            'dispatched_at' => now()->setDate(2026, 12, 1)->setTime(9, 30),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertSee('メンテナンスのお知らせ')
            ->assertSee('7 件')
            ->assertSee('2026/12/01 09:30')
            ->assertSee('運営 太郎')
            ->assertSee('1 行目')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_show_returns_404_for_unknown_announcement(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.announcements.show', '01JZZZZZZZZZZZZZZZZZZZZZZZ'))
            ->assertNotFound();
    }

    public function test_create_lists_non_draft_certifications_and_in_progress_students_only(): void
    {
        Certification::factory()->published()->create(['name' => '公開中の資格']);
        Certification::factory()->archived()->create(['name' => 'アーカイブの資格']);
        Certification::factory()->draft()->create(['name' => '下書きの資格']);
        User::factory()->student()->inProgress()->create(['name' => '受講中 一郎']);
        User::factory()->student()->graduated()->create(['name' => '卒業 二郎']);
        User::factory()->student()->invited()->create(['name' => '招待中 三郎']);
        User::factory()->coach()->inProgress()->create(['name' => 'コーチ 四郎']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.announcements.create'))
            ->assertOk()
            ->assertSee('公開中の資格')
            ->assertSee('アーカイブの資格')
            ->assertDontSee('下書きの資格')
            ->assertSee('受講中 一郎')
            ->assertDontSee('卒業 二郎')
            ->assertDontSee('招待中 三郎')
            ->assertDontSee('コーチ 四郎');
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
