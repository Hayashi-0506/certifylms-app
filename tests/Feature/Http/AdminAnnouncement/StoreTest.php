<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AdminAnnouncement;

use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `POST /admin/announcements`(お知らせの配信)を検証する。
 * 配信対象 3 種類の宛先、配信履歴の記録、通知基盤(アプリ内通知 + メール)への配信、バリデーション、対象 0 人の配信。
 */
class StoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_students_sends_to_every_in_progress_student_and_records_history(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $students = User::factory()->student()->inProgress()->count(3)->create();
        $graduated = User::factory()->student()->graduated()->create();
        $invited = User::factory()->student()->invited()->create();
        $withdrawn = User::factory()->student()->withdrawn()->create();
        $withdrawn->delete();
        $coach = User::factory()->coach()->inProgress()->create();

        $response = $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => '年末年始の運営休止について',
            'body' => "12/29〜1/3 は休止します。\nよろしくお願いします。",
            'target_type' => 'all_students',
        ]);

        $announcement = Announcement::sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))
            ->assertSessionHas('success', 'お知らせを 3 名に配信しました。');

        $this->assertSame('年末年始の運営休止について', $announcement->title);
        $this->assertSame('all_students', $announcement->target_type->value);
        $this->assertNull($announcement->target_certification_id);
        $this->assertNull($announcement->target_user_id);
        $this->assertSame(3, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
        $this->assertSame($admin->id, $announcement->created_by_user_id);

        Notification::assertSentTo($students, AdminAnnouncementNotification::class);
        foreach ([$graduated, $invited, $withdrawn, $coach, $admin] as $user) {
            Notification::assertNotSentTo($user, AdminAnnouncementNotification::class);
        }
    }

    public function test_certification_target_sends_only_to_learning_students_of_the_certification(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $learning = Enrollment::factory()->learning()->create(['certification_id' => $certification->id])->user;
        $passed = Enrollment::factory()->passed()->create(['certification_id' => $certification->id])->user;
        $other = Enrollment::factory()->learning()->create()->user;
        $graduatedUser = User::factory()->student()->graduated()->create();
        Enrollment::factory()->learning()->create(['certification_id' => $certification->id, 'user_id' => $graduatedUser->id]);
        $trashedEnrollment = Enrollment::factory()->learning()->create(['certification_id' => $certification->id]);
        $trashedEnrollment->delete();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => '教材更新のお知らせ',
            'body' => '演習問題を追加しました。',
            'target_type' => 'certification',
            'target_certification_id' => $certification->id,
        ])->assertRedirect();

        $announcement = Announcement::sole();
        $this->assertSame($certification->id, $announcement->target_certification_id);
        $this->assertNull($announcement->target_user_id);
        $this->assertSame(1, $announcement->dispatched_count);

        Notification::assertSentTo($learning, AdminAnnouncementNotification::class);
        foreach ([$passed, $other, $graduatedUser, $trashedEnrollment->user] as $user) {
            Notification::assertNotSentTo($user, AdminAnnouncementNotification::class);
        }
    }

    public function test_user_target_sends_only_to_the_selected_student(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $target = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => '個別のご案内',
            'body' => '面談を予約してください。',
            'target_type' => 'user',
            'target_user_id' => $target->id,
        ])->assertRedirect();

        $announcement = Announcement::sole();
        $this->assertSame($target->id, $announcement->target_user_id);
        $this->assertNull($announcement->target_certification_id);
        $this->assertSame(1, $announcement->dispatched_count);

        Notification::assertSentToTimes($target, AdminAnnouncementNotification::class, 1);
        Notification::assertNotSentTo($other, AdminAnnouncementNotification::class);
    }

    public function test_notification_reaches_list_unread_badge_and_detail_page(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'システムメンテナンスのお知らせ',
            'body' => str_repeat('長い本文です。', 30),
            'target_type' => 'user',
            'target_user_id' => $student->id,
        ])->assertRedirect();

        $notification = $student->notifications()->sole();
        $this->assertSame(AdminAnnouncementNotification::class, $notification->type);
        $this->assertNull($notification->read_at);
        $this->assertSame('admin_announcement', $notification->data['notification_type']);
        $this->assertSame('システムメンテナンスのお知らせ', $notification->data['title']);
        $this->assertSame(str_repeat('長い本文です。', 30), $notification->data['body']);
        $this->assertSame(route('notifications.show', $notification->id, false), $notification->data['url']);
        $this->assertSame(1, $student->unreadNotifications()->count());

        // 一覧の行クリック(既読化)→ 通知詳細ページで全文を読める
        $this->actingAs($student)
            ->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.show', $notification->id, false));
        $this->actingAs($student)
            ->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('運営からのお知らせ')
            ->assertSee(str_repeat('長い本文です。', 30));
    }

    public function test_no_recipients_records_history_with_zero_count(): void
    {
        Notification::fake();
        $this->freezeSecond();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->passed()->create(['certification_id' => $certification->id]);

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '教材更新のお知らせ',
                'body' => '本文',
                'target_type' => 'certification',
                'target_certification_id' => $certification->id,
            ]);

        $announcement = Announcement::sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))
            ->assertSessionHas('success', 'お知らせを 0 名に配信しました。');

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertTrue($announcement->dispatched_at->equalTo(now()));
        $this->assertSame($certification->id, $announcement->target_certification_id);
        $this->assertSame($admin->id, $announcement->created_by_user_id);
        Notification::assertNothingSent();

        $this->actingAs($admin)
            ->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertSee('0 件')
            ->assertSee(now()->format('Y/m/d H:i'));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function prohibitedTargets(): array
    {
        return [
            '全受講生に対象資格' => ['all_students', ['target_certification_id']],
            '全受講生に対象受講生' => ['all_students', ['target_user_id']],
            '全受講生に両方' => ['all_students', ['target_certification_id', 'target_user_id']],
            '資格指定に対象受講生' => ['certification', ['target_user_id']],
            'ユーザー指定に対象資格' => ['user', ['target_certification_id']],
        ];
    }

    /**
     * @param list<string> $prohibited
     */
    #[DataProvider('prohibitedTargets')]
    public function test_target_of_other_type_is_rejected_and_reset_on_the_form(string $targetType, array $prohibited): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $ids = [
            'target_certification_id' => Certification::factory()->published()->create()->id,
            'target_user_id' => User::factory()->student()->inProgress()->create()->id,
        ];
        $messages = [
            'target_certification_id' => '配信対象 が 資格指定 以外の場合、対象資格 は指定できません。',
            'target_user_id' => '配信対象 が ユーザー指定 以外の場合、対象受講生 は指定できません。',
        ];
        $allowed = ['certification' => ['target_certification_id'], 'user' => ['target_user_id']][$targetType] ?? [];
        $sent = array_intersect_key($ids, array_flip([...$allowed, ...$prohibited]));

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), ['title' => 'タイトル', 'body' => '本文', 'target_type' => $targetType] + $sent)
            ->assertRedirect(route('admin.announcements.create'))
            ->assertSessionHasErrors(array_intersect_key($messages, array_flip($prohibited)));

        $this->assertSame($prohibited, session('errors')->keys(), '選んだタイプの欄はエラーにならない');
        $this->assertDatabaseCount('announcements', 0);
        Notification::assertNothingSent();

        // 作成画面に戻ると、指定できない欄は未選択に戻り、選んだタイプの欄は選択を保つ(そのまま再送信できる)
        $page = $this->actingAs($admin)->get(route('admin.announcements.create'))->assertOk();
        foreach ($prohibited as $field) {
            $page->assertSee($messages[$field])
                ->assertDontSee('value="'.$ids[$field].'" selected', false);
        }
        foreach ($allowed as $field) {
            $page->assertSee('value="'.$ids[$field].'" selected', false);
        }
    }

    public function test_empty_target_of_other_type_is_accepted(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.announcements.store'), [
                'title' => 'タイトル',
                'body' => '本文',
                'target_type' => 'user',
                'target_user_id' => $student->id,
                'target_certification_id' => '',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertNull(Announcement::sole()->target_certification_id);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'タイトル未入力' => [['title' => ''], 'title', 'タイトル を入力してください。'],
            'タイトル 201 文字' => [['title' => str_repeat('あ', 201)], 'title', 'タイトル は 200 文字以内で入力してください。'],
            '本文未入力' => [['body' => ''], 'body', '本文 を入力してください。'],
            '本文 5001 文字' => [['body' => str_repeat('あ', 5001)], 'body', '本文 は 5000 文字以内で入力してください。'],
            '配信対象未選択' => [['target_type' => ''], 'target_type', '配信対象 を入力してください。'],
            '資格指定で資格未選択' => [['target_type' => 'certification'], 'target_certification_id', '配信対象 が 資格指定 の場合、対象資格 を入力してください。'],
            '資格指定で不正な ID' => [['target_type' => 'certification', 'target_certification_id' => 'abc'], 'target_certification_id', '対象資格 は有効な ULID 形式で指定してください。'],
            'ユーザー指定で受講生未選択' => [['target_type' => 'user'], 'target_user_id', '配信対象 が ユーザー指定 の場合、対象受講生 を入力してください。'],
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalidPayloads')]
    public function test_validation_errors(array $override, string $field, string $message): void
    {
        Notification::fake();
        User::factory()->student()->inProgress()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), array_merge([
                'title' => 'タイトル',
                'body' => '本文',
                'target_type' => 'all_students',
            ], $override))
            ->assertRedirect(route('admin.announcements.create'))
            ->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseCount('announcements', 0);
        Notification::assertNothingSent();
    }

    public function test_unknown_target_type_is_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.announcements.store'), [
                'title' => 'タイトル',
                'body' => '本文',
                'target_type' => 'coaches',
            ])
            ->assertSessionHasErrors('target_type');

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_draft_certification_and_non_selectable_users_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Certification::factory()->draft()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $graduated = User::factory()->student()->graduated()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'タイトル', 'body' => '本文', 'target_type' => 'certification', 'target_certification_id' => $draft->id,
            ])
            ->assertSessionHasErrors(['target_certification_id' => '選択された 対象資格 は無効です。']);

        foreach ([$coach, $graduated, $admin] as $user) {
            $this->actingAs($admin)
                ->post(route('admin.announcements.store'), [
                    'title' => 'タイトル', 'body' => '本文', 'target_type' => 'user', 'target_user_id' => $user->id,
                ])
                ->assertSessionHasErrors(['target_user_id' => '選択された 対象受講生 は無効です。']);
        }

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'タイトル', 'body' => '本文', 'target_type' => 'user', 'target_user_id' => (string) Str::ulid(),
            ])
            ->assertSessionHasErrors('target_user_id');

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_boundary_lengths_are_accepted(): void
    {
        Notification::fake();
        User::factory()->student()->inProgress()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.announcements.store'), [
                'title' => str_repeat('あ', 200),
                'body' => str_repeat('あ', 5000),
                'target_type' => 'all_students',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseCount('announcements', 1);
    }
}
