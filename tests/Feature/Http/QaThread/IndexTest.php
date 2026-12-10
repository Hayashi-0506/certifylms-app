<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GET /qa-board` の閲覧範囲・絞り込み・並び順・ページネーション・クエリ数を検証する。
 */
class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_sees_threads_of_all_published_certifications_only(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $published = Certification::factory()->published()->create();
        $archived = Certification::factory()->archived()->create();
        $visible = QaThread::factory()->forCertification($published)->create(['title' => '公開資格の質問']);
        QaThread::factory()->forCertification($archived)->create(['title' => 'アーカイブ資格の質問']);

        $this->actingAs($student)
            ->get(route('qa-board.index'))
            ->assertOk()
            ->assertSee($visible->title)
            ->assertDontSee('アーカイブ資格の質問');
    }

    public function test_coach_sees_only_assigned_published_certifications(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $assigned = Certification::factory()->published()->create();
        $notAssigned = Certification::factory()->published()->create();
        $assignedArchived = Certification::factory()->archived()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $assigned->id, 'user_id' => $coach->id]);
        CertificationCoachAssignment::factory()->create(['certification_id' => $assignedArchived->id, 'user_id' => $coach->id]);

        QaThread::factory()->forCertification($assigned)->create(['title' => '担当資格の質問']);
        QaThread::factory()->forCertification($notAssigned)->create(['title' => '担当外資格の質問']);
        QaThread::factory()->forCertification($assignedArchived)->create(['title' => '公開停止中の担当資格の質問']);

        $this->actingAs($coach)
            ->get(route('qa-board.index'))
            ->assertOk()
            ->assertSee('担当資格の質問')
            ->assertDontSee('担当外資格の質問')
            ->assertDontSee('公開停止中の担当資格の質問');
    }

    public function test_filters_by_status_certification_and_keyword(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certA = Certification::factory()->published()->create();
        $certB = Certification::factory()->published()->create();
        QaThread::factory()->forCertification($certA)->open()->create(['title' => 'A未解決', 'body' => 'サブネットの計算']);
        QaThread::factory()->forCertification($certA)->resolved()->create(['title' => 'A解決済', 'body' => '正規化']);
        QaThread::factory()->forCertification($certB)->open()->create(['title' => 'B未解決', 'body' => 'サブネットの計算']);

        $this->actingAs($student)
            ->get(route('qa-board.index', ['status' => 'resolved']))
            ->assertSee('A解決済')
            ->assertDontSee('A未解決')
            ->assertDontSee('B未解決');

        $this->actingAs($student)
            ->get(route('qa-board.index', ['certification_id' => $certB->id]))
            ->assertSee('B未解決')
            ->assertDontSee('A未解決');

        $this->actingAs($student)
            ->get(route('qa-board.index', ['keyword' => 'サブネット', 'status' => 'unresolved']))
            ->assertSee('A未解決')
            ->assertSee('B未解決')
            ->assertDontSee('A解決済');
    }

    public function test_keyword_treats_like_wildcards_literally(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        QaThread::factory()->forCertification($cert)->create(['title' => '稼働率は 100% になる？', 'body' => '本文']);
        QaThread::factory()->forCertification($cert)->create(['title' => '別の質問', 'body' => '本文']);

        $this->actingAs($student)
            ->get(route('qa-board.index', ['keyword' => '%']))
            ->assertSee('稼働率は 100% になる？')
            ->assertDontSee('別の質問');
    }

    public function test_threads_are_listed_newest_first_with_pagination(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        QaThread::factory()->forCertification($cert)->count(20)->create(['created_at' => now()->subDays(2)]);
        QaThread::factory()->forCertification($cert)->create(['title' => '最古の質問', 'created_at' => now()->subDays(10)]);
        QaThread::factory()->forCertification($cert)->create(['title' => '最新の質問', 'created_at' => now()]);

        $response = $this->actingAs($student)->get(route('qa-board.index'));
        $response->assertOk()->assertSee('最新の質問')->assertDontSee('最古の質問');
        $this->assertSame(22, $response->viewData('threads')->total());
        $this->assertSame('最新の質問', $response->viewData('threads')->first()->title);

        $this->actingAs($student)
            ->get(route('qa-board.index', ['page' => 2]))
            ->assertSee('最古の質問');
    }

    public function test_query_count_does_not_grow_with_number_of_threads(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        /** @return list<string> 実行された SQL(バインド値なし) */
        $captureQueries = function () use ($student): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($student)->get(route('qa-board.index'))->assertOk();
            $queries = array_map(fn (array $q) => $q['query'], DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->makeThreadsWithReplies($cert, 2);

        // 同一テスト内の初回リクエストにだけ起きる差(認証ユーザーのリレーション読み込み等)を計測から除くため 1 回空打ちする
        $captureQueries();

        $few = $captureQueries();

        $this->makeThreadsWithReplies($cert, 10);
        $many = $captureQueries();

        $this->assertSame(
            count($few),
            count($many),
            "一覧のクエリ数がスレッド件数(2 件 → 12 件)で変化しています。N+1 の場合は 10 本以上増えます。\n"
            ."増えた SQL:\n".implode("\n", $this->diffQueries($many, $few))
            ."\n減った SQL:\n".implode("\n", $this->diffQueries($few, $many)),
        );
    }

    /**
     * $a にあって $b にない SQL(重複は回数で比較)を返す。
     *
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<string>
     */
    private function diffQueries(array $a, array $b): array
    {
        foreach ($b as $sql) {
            $index = array_search($sql, $a, true);
            if ($index !== false) {
                unset($a[$index]);
            }
        }

        return array_values($a);
    }

    public function test_graduated_student_is_forbidden(): void
    {
        $student = User::factory()->student()->graduated()->create();

        $this->actingAs($student)->get(route('qa-board.index'))->assertForbidden();
    }

    public function test_admin_cannot_use_public_board(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();

        $this->actingAs($admin)->get(route('qa-board.index'))->assertForbidden();
    }

    private function makeThreadsWithReplies(Certification $cert, int $count): void
    {
        QaThread::factory()->forCertification($cert)->count($count)->create()
            ->each(fn (QaThread $t) => QaReply::factory()->forThread($t)->count(2)->create());
    }
}
