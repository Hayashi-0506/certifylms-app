<?php

declare(strict_types=1);

namespace Tests\Feature\Http\KeywordSearch;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * キーワード検索で、LIKE のワイルドカード(% と _)とエスケープ文字を文字どおりに検索することを検証する。
 */
class WildcardTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    #[DataProvider('keywordProvider')]
    public function test_admin_lists_treat_wildcards_literally(string $keyword): void
    {
        $hit = "合致{$keyword}あり";
        $admin = User::factory()->admin()->create(['name' => '管理者', 'email' => 'admin@example.com']);
        foreach ([$hit, '対象外'] as $i => $name) {
            $user = User::factory()->student()->inProgress()->create(['name' => $name, 'email' => "s{$i}@example.com"]);
            $certification = Certification::factory()->published()->create(['name' => $name]);
            $enrollment = Enrollment::factory()->for($user)->for($certification)->learning()->create();
            MockExam::factory()->forCertification($certification)->create(['title' => $name]);
            ChatRoom::factory()->for($enrollment)->create();
        }

        $get = fn (string $route) => $this->actingAs($admin)->get(route($route, ['keyword' => $keyword]))->assertOk();

        $this->assertSame([$hit], $get('admin.users.index')->viewData('users')->pluck('name')->all());
        $this->assertSame([$hit], $get('admin.certifications.index')->viewData('certifications')->pluck('name')->all());
        $this->assertSame([$hit], $get('admin.mock-exams.index')->viewData('mockExams')->pluck('title')->all());
        $this->assertSame([$hit], $get('enrollments.index')->viewData('enrollments')->pluck('user.name')->all());
        $this->assertSame([$hit], ChatRoom::query()->filterForAdmin(['keyword' => $keyword])->get()->pluck('enrollment.user.name')->all());
    }

    #[DataProvider('keywordProvider')]
    public function test_coach_chat_filter_treats_wildcards_literally(string $keyword): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        foreach (["合致{$keyword}あり", '対象外'] as $i => $name) {
            $student = User::factory()->student()->inProgress()->create(['name' => $name, 'email' => "s{$i}@example.com"]);
            $room = ChatRoom::factory()->for(Enrollment::factory()->for($student)->learning())->create();
            ChatMember::factory()->for($room, 'chatRoom')->for($coach)->create();
        }

        $names = ChatRoom::query()->forUser($coach)->filterForCoach($coach, ['keyword' => $keyword])->get()->pluck('enrollment.user.name');

        $this->assertSame(["合致{$keyword}あり"], $names->all());
    }

    #[DataProvider('keywordProvider')]
    public function test_content_search_treats_wildcards_literally(string $keyword): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->for($student)->for($certification)->learning()->create();
        [, $chapter] = $this->makePartChain($certification);
        Section::query()->update(['title' => '対象外', 'body' => '対象外']);
        $inTitle = Section::factory()->forChapter($chapter)->published()->create(['title' => "合致{$keyword}あり", 'body' => '本文']);
        $inBody = Section::factory()->forChapter($chapter)->published()->create(['title' => '題名', 'body' => "合致{$keyword}あり"]);

        $found = $this->actingAs($student)
            ->get(route('contents.search', ['certification_id' => $certification->id, 'keyword' => $keyword]))
            ->assertOk()->viewData('paginator')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$inTitle->id, $inBody->id], $found);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function keywordProvider(): array
    {
        return ['%' => ['%'], '_' => ['_'], '!' => ['!'], 'バックスラッシュ' => ['\\'], '組み合わせ' => ['50%_!']];
    }
}
