<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Services\AnnouncementRecipientService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 開発用 管理者お知らせシーダー。
 *
 * 配信対象の 3 種類(全受講生 / 資格指定 / ユーザー指定)のお知らせを 1 件ずつ、admin@certify-lms.test の配信として投入し、
 * 各お知らせの対象受講生へ通知(AdminAnnouncementNotification)を notifications テーブルへ直接投入する。
 * 対象の解決は本番の配信と同じ AnnouncementRecipientService を使い、配信件数 = 投入した通知の件数にする。
 *
 * - 全受講生: 受講中の受講生全員
 * - 資格指定: 「基本情報技術者試験」を学習中の受講生(固定の student@ を含む)
 * - ユーザー指定: 固定の student@ のみ(未読のまま残し、通知一覧・未読バッジ・通知詳細を確認できるようにする)
 *
 * 依存順序: UserSeeder → CertificationSeeder → EnrollmentSeeder → 本 Seeder。メールは送信しない。
 */
final class AnnouncementSeeder extends Seeder
{
    public function __construct(private readonly AnnouncementRecipientService $recipientService) {}

    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@certify-lms.test')->first();
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $certification = Certification::query()->where('name', '基本情報技術者試験')->first();

        if ($admin === null || $student === null || $certification === null) {
            $this->command?->warn('AnnouncementSeeder: 固定 admin / student / 基本情報技術者試験 が見つかりません。先行 Seeder を確認してください。');

            return;
        }

        $this->dispatch(
            admin: $admin,
            title: '年末年始の運営休止について',
            body: "いつも Certify LMS をご利用いただきありがとうございます。\n\n12/29(火)〜1/3(日)は運営を休止します。\n期間中の chat・質問掲示板への返信は 1/4(月)以降となります。\n教材の閲覧・演習・模試は通常どおりご利用いただけます。",
            targetType: AnnouncementTargetType::AllStudents,
            dispatchedAt: now()->subDays(5)->setTime(10, 0),
        );

        $this->dispatch(
            admin: $admin,
            title: '基本情報技術者試験の教材を更新しました',
            body: "基本情報技術者試験の「ネットワーク」パートに、サブネット計算の演習問題を 20 問追加しました。\n模試の出題範囲も新しい試験要綱に合わせて更新しています。",
            targetType: AnnouncementTargetType::Certification,
            dispatchedAt: now()->subDays(2)->setTime(15, 30),
            certification: $certification,
        );

        $this->dispatch(
            admin: $admin,
            title: '面談予約についてのご案内',
            body: "{$student->name} さん\n\n先月分の面談がまだ予約されていません。\n学習の進め方の相談もできますので、ダッシュボードから面談を予約してください。",
            targetType: AnnouncementTargetType::User,
            dispatchedAt: now()->subHours(3),
            user: $student,
        );
    }

    private function dispatch(
        User $admin,
        string $title,
        string $body,
        AnnouncementTargetType $targetType,
        Carbon $dispatchedAt,
        ?Certification $certification = null,
        ?User $user = null,
    ): void {
        $recipients = $this->recipientService->resolve($targetType, $certification?->id, $user?->id);

        // 配信日時に合わせて created_at / updated_at も過去日時にするため forceCreate を使う
        $announcement = Announcement::forceCreate([
            'title' => $title,
            'body' => $body,
            'target_type' => $targetType->value,
            'target_certification_id' => $certification?->id,
            'target_user_id' => $user?->id,
            'dispatched_count' => $recipients->count(),
            'dispatched_at' => $dispatchedAt,
            'created_by_user_id' => $admin->id,
            'created_at' => $dispatchedAt,
            'updated_at' => $dispatchedAt,
        ]);

        foreach ($recipients as $recipient) {
            // 通知 ID を先に採番し、通知詳細ページへの遷移先(data.url)と notifications.id を一致させる
            $notification = new AdminAnnouncementNotification($announcement);
            $notification->id = strtolower((string) Str::ulid());

            $recipient->notifications()->create([
                'id' => $notification->id,
                'type' => $notification::class,
                'data' => $notification->toArray($recipient),
                'read_at' => null,
                'created_at' => $dispatchedAt,
                'updated_at' => $dispatchedAt,
            ]);
        }
    }
}
