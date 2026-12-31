<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * 開発用 通知シーダー。
 *
 * **設計思想(Seeder 業界標準: 固定アカウント + 状態網羅)**:
 *
 * 1. 固定の受講生(`student@certify-lms.test`)・コーチ(`coach@certify-lms.test`)に、
 *    1 ページ(20 件)を超える件数の通知を投入し、一覧のページネーションと「未読のみ」タブを確認できるようにする。
 *
 * 2. 既読 / 未読を混在させる(3 件に 1 件を既読)。
 *
 * 3. 種別を混在させ、行クリック時の遷移先がすべて実在する画面になるよう、
 *    先行 Seeder が作った実データ(質問への回答 / チャットメッセージ / 面談)から通知 data を組み立てる
 *    (AppNotification::toArray() をそのまま使うため、本番の通知と同じ形になる)。
 *
 * 依存順序: UserSeeder → MentoringSeeder(面談)→ ChatSeeder → QaBoardSeeder → 本 Seeder。
 * メールは送信せず notifications テーブルへ直接投入する。
 */
final class NotificationSeeder extends Seeder
{
    private const NOTIFICATIONS_PER_USER = 26;

    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $coach = User::query()->where('email', 'coach@certify-lms.test')->first();

        if ($student !== null) {
            $this->seedFor($student, $this->studentSources($student));
        }

        if ($coach !== null) {
            $this->seedFor($coach, $this->coachSources($coach));
        }
    }

    /**
     * @param Collection<int, AppNotification> $sources
     */
    private function seedFor(User $user, Collection $sources): void
    {
        if ($sources->isEmpty()) {
            $this->command?->warn("NotificationSeeder: {$user->email} の通知元データがありません。先行 Seeder を確認してください。");

            return;
        }

        for ($i = 0; $i < self::NOTIFICATIONS_PER_USER; $i++) {
            /** @var AppNotification $notification */
            $notification = $sources[$i % $sources->count()];
            $createdAt = now()->subHours($i * 7 + 1);

            $user->notifications()->create([
                'id' => strtolower((string) Str::ulid()),
                'type' => $notification::class,
                'data' => $notification->toArray($user),
                // 新しい方から 3 件に 1 件を既読(先頭は未読)
                'read_at' => $i % 3 === 2 ? $createdAt->copy()->addMinutes(30) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }
    }

    /**
     * 受講生向け: 自分の質問への回答 / 自分のチャットルームの新着 / 自分の面談のキャンセル(コーチ起点)。
     *
     * @return Collection<int, AppNotification>
     */
    private function studentSources(User $student): Collection
    {
        $replies = QaReply::query()
            ->whereHas('thread', fn ($q) => $q->where('user_id', $student->id))
            ->where('user_id', '!=', $student->id)
            ->with(['thread', 'user'])
            ->latest()
            ->limit(6)
            ->get()
            ->map(fn (QaReply $reply) => new QaReplyReceivedNotification($reply));

        $meetings = Meeting::query()
            ->where('student_id', $student->id)
            ->with(['coach', 'student'])
            ->latest('scheduled_at')
            ->limit(3)
            ->get()
            ->map(fn (Meeting $meeting) => new MeetingCanceledNotification($meeting, $meeting->coach));

        return $this->interleave($replies, $this->chatSources($student), $meetings);
    }

    /**
     * コーチ向け: 担当面談の予約 / 担当チャットルームの新着。
     *
     * @return Collection<int, AppNotification>
     */
    private function coachSources(User $coach): Collection
    {
        $meetings = Meeting::query()
            ->where('coach_id', $coach->id)
            ->with(['student'])
            ->latest('scheduled_at')
            ->limit(6)
            ->get()
            ->map(fn (Meeting $meeting) => new MeetingReservedNotification($meeting));

        return $this->interleave($meetings, $this->chatSources($coach));
    }

    /**
     * @return Collection<int, AppNotification>
     */
    private function chatSources(User $user): Collection
    {
        $roomIds = ChatMember::query()->where('user_id', $user->id)->pluck('chat_room_id');

        return ChatMessage::query()
            ->whereIn('chat_room_id', $roomIds)
            ->where('sender_user_id', '!=', $user->id)
            ->with('sender')
            ->latest()
            ->limit(6)
            ->get()
            ->map(fn (ChatMessage $message) => new ChatMessageReceivedNotification($message));
    }

    /**
     * 種別が交互に並ぶよう、複数の通知元を 1 件ずつ交互に取り出して 1 列にする。
     *
     * @param Collection<int, AppNotification> ...$groups
     *
     * @return Collection<int, AppNotification>
     */
    private function interleave(Collection ...$groups): Collection
    {
        $result = collect();
        $max = collect($groups)->map->count()->max() ?? 0;

        for ($i = 0; $i < $max; $i++) {
            foreach ($groups as $group) {
                if ($group->has($i)) {
                    $result->push($group[$i]);
                }
            }
        }

        return $result->values();
    }
}
