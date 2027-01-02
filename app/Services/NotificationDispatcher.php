<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 業務イベント通知(AppNotification)の配信窓口。全ての通知はここを通して送る。
 *
 * 配信対象の制御:
 * - ロール: 受講生 / コーチのみ(管理者向け通知は本 MVP のスコープ外)
 * - 利用状態: 受講中(in_progress)のユーザーのみ。招待中 / 卒業 / 退会済は受け取らない
 * - イベントを起こした本人(actor)には送らない。同一ユーザーへの重複送信もしない
 *
 * 通知 ID(notifications.id)は受信者ごとに ULID で採番する(database / mail の両チャネルで同じ値)。
 *
 * 実際の送信は worker が行い、ここではキューに積むだけ。送信の失敗(SMTP 障害など)は worker が再試行し、
 * 呼び出し元のリクエストには影響しない。キューに積む処理の失敗でも業務処理(回答投稿・面談予約など)を失敗させないよう、
 * 受信者ごとに例外を捕捉して report() し、他の受信者の分は続ける。
 *
 * 呼び出し側はトランザクションのコミット後(DB::afterCommit)に呼ぶこと。例外は、積んだジョブと業務データを
 * 同じトランザクションで確定させたい場合(DispatchAnnouncementJob / SendMeetingReminderAction)だけ。
 * そのときは通知に beforeCommit() を指定して呼ぶ。DB エラーは握りつぶさずに投げ、全体をロールバックさせる。
 */
final class NotificationDispatcher
{
    /**
     * @param User|iterable<User|null>|null $recipients
     *
     * @return int キューに積めた人数(配信対象外・積むのに失敗した人は含まない)
     */
    public function send(User|iterable|null $recipients, AppNotification $notification, ?User $actor = null): int
    {
        return $this->eligibleRecipients($recipients, $actor)
            ->filter(function (User $recipient) use ($notification): bool {
                try {
                    // notifications.id は ULID。Laravel 標準の UUID 採番に任せず、受信者ごとに採番してから送る
                    $personal = clone $notification;
                    $personal->id = strtolower((string) Str::ulid());

                    $recipient->notify($personal);

                    return true;
                } catch (Throwable $e) {
                    if ($e instanceof QueryException && DB::transactionLevel() > 0) {
                        throw $e;
                    }

                    report($e);

                    return false;
                }
            })
            ->count();
    }

    public function isEligible(User $user): bool
    {
        return in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $user->status === UserStatus::InProgress
            && ! $user->trashed();
    }

    /**
     * @param User|iterable<User|null>|null $recipients
     *
     * @return Collection<int, User>
     */
    public function eligibleRecipients(User|iterable|null $recipients, ?User $actor = null): Collection
    {
        $users = $recipients instanceof User ? [$recipients] : ($recipients ?? []);

        return collect($users)
            ->filter(fn ($user) => $user instanceof User)
            ->reject(fn (User $user) => $actor !== null && $user->id === $actor->id)
            ->filter(fn (User $user) => $this->isEligible($user))
            ->unique('id')
            ->values();
    }
}
