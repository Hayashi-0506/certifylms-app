<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * スレッドの投稿 / 編集 / 削除(受講生・投稿者本人)を検証する。
 */
class CrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_open_create_form(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $published = Certification::factory()->published()->create(['name' => '公開中の資格']);
        Certification::factory()->draft()->create(['name' => '下書きの資格']);

        $this->actingAs($student)
            ->get(route('qa-board.create'))
            ->assertOk()
            ->assertSee($published->name)
            ->assertDontSee('下書きの資格');
    }

    public function test_student_can_post_thread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $response = $this->actingAs($student)->post(route('qa-board.store'), [
            'certification_id' => $cert->id,
            'title' => 'サブネットマスクの計算',
            'body' => '/26 のホスト数が分かりません。',
        ]);

        $thread = QaThread::query()->sole();
        $response->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame($student->id, $thread->user_id);
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
    }

    public function test_coach_cannot_post_thread(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create(['certification_id' => $cert->id, 'user_id' => $coach->id]);

        $this->actingAs($coach)->get(route('qa-board.create'))->assertForbidden();
        $this->actingAs($coach)
            ->post(route('qa-board.store'), ['certification_id' => $cert->id, 'title' => 't', 'body' => 'b'])
            ->assertForbidden();

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_store_validates_required_and_length(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)
            ->post(route('qa-board.store'), [
                'certification_id' => '',
                'title' => str_repeat('あ', 201),
                'body' => str_repeat('あ', 5001),
            ])
            ->assertSessionHasErrors(['certification_id', 'title', 'body']);

        $this->actingAs($student)
            ->post(route('qa-board.store'), [])
            ->assertSessionHasErrors(['certification_id', 'title', 'body']);
    }

    #[DataProvider('blankTextProvider')]
    public function test_store_rejects_blank_only_title_and_body(string $blank): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $this->actingAs($student)
            ->post(route('qa-board.store'), ['certification_id' => $cert->id, 'title' => $blank, 'body' => $blank])
            ->assertSessionHasErrors(['title', 'body']);

        $this->assertDatabaseCount('qa_threads', 0);
    }

    #[DataProvider('blankTextProvider')]
    public function test_update_rejects_blank_only_title_and_body(string $blank): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->create(['title' => '元のタイトル']);

        $this->actingAs($student)
            ->patch(route('qa-board.update', $thread), ['title' => $blank, 'body' => $blank])
            ->assertSessionHasErrors(['title', 'body']);

        $this->assertSame('元のタイトル', $thread->refresh()->title);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankTextProvider(): array
    {
        return [
            '全角空白のみ' => ['　　'],
            '半角空白のみ' => ['   '],
            '全角・半角・改行の混在' => [" 　\n　 "],
        ];
    }

    public function test_store_accepts_text_surrounded_by_full_width_spaces(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $this->actingAs($student)
            ->post(route('qa-board.store'), ['certification_id' => $cert->id, 'title' => '　質問　', 'body' => '　本文　'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('qa_threads', 1);
    }

    public function test_store_rejects_unpublished_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $archived = Certification::factory()->archived()->create();

        $this->actingAs($student)
            ->post(route('qa-board.store'), ['certification_id' => $archived->id, 'title' => 't', 'body' => 'b'])
            ->assertSessionHasErrors('certification_id');

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_author_can_update_title_and_body_but_not_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->create();
        $originalCertificationId = $thread->certification_id;
        $other = Certification::factory()->published()->create();

        $this->actingAs($student)->get(route('qa-board.edit', $thread))->assertOk();

        $this->actingAs($student)
            ->patch(route('qa-board.update', $thread), [
                'certification_id' => $other->id,
                'title' => '更新後タイトル',
                'body' => '更新後本文',
            ])
            ->assertRedirect(route('qa-board.show', $thread));

        $thread->refresh();
        $this->assertSame('更新後タイトル', $thread->title);
        $this->assertSame('更新後本文', $thread->body);
        $this->assertSame($originalCertificationId, $thread->certification_id);
    }

    public function test_other_student_cannot_edit_or_update(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['title' => '元のタイトル']);

        $this->actingAs($other)->get(route('qa-board.edit', $thread))->assertForbidden();
        $this->actingAs($other)
            ->patch(route('qa-board.update', $thread), ['title' => '改ざん', 'body' => '改ざん'])
            ->assertForbidden();

        $this->assertSame('元のタイトル', $thread->refresh()->title);
    }

    public function test_author_can_delete_thread_without_replies(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->create();

        $this->actingAs($student)
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_author_cannot_delete_thread_with_replies(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($student)->create();
        QaReply::factory()->forThread($thread)->create();

        $this->actingAs($student)
            ->from(route('qa-board.show', $thread))
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('error', '回答が付いているスレッドは削除できません。');

        $this->actingAs($student)
            ->deleteJson(route('qa-board.destroy', $thread))
            ->assertStatus(409);

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }

    public function test_author_gets_not_found_for_thread_of_unpublished_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()
            ->byUser($student)
            ->forCertification(Certification::factory()->archived()->create())
            ->create();

        $this->actingAs($student)->get(route('qa-board.edit', $thread))->assertNotFound();
        $this->actingAs($student)->patch(route('qa-board.update', $thread), ['title' => 't', 'body' => 'b'])->assertNotFound();
        $this->actingAs($student)->delete(route('qa-board.destroy', $thread))->assertNotFound();
        $this->actingAs($student)->post(route('qa-board.resolve', $thread))->assertNotFound();

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }

    public function test_other_student_cannot_delete_thread(): void
    {
        $other = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($other)->delete(route('qa-board.destroy', $thread))->assertForbidden();

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }
}
