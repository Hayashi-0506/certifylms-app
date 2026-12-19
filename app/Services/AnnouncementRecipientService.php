<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 管理者お知らせの配信対象(受講生集合)を解決するサービス。
 *
 * - 全受講生: 受講中(in_progress)の受講生全員
 * - 資格指定: 指定資格の受講登録が「学習中」の受講中の受講生(削除済みの受講登録は除く)
 * - ユーザー指定: 指定した受講中の受講生 1 名
 *
 * コーチ / 管理者、招待中 / 卒業 / 退会済のユーザーは含めない。最終的な配信可否は
 * NotificationDispatcher::eligibleRecipients() でも判定する(配信 Action と Seeder で同じ結果になるよう共通化)。
 */
final class AnnouncementRecipientService
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /**
     * @return Collection<int, User>
     */
    public function resolve(AnnouncementTargetType $targetType, ?string $certificationId = null, ?string $userId = null): Collection
    {
        $students = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->when(
                $targetType === AnnouncementTargetType::Certification,
                fn (Builder $q) => $q->whereHas('enrollments', fn (Builder $e) => $e
                    ->where('certification_id', $certificationId)
                    ->where('status', EnrollmentStatus::Learning->value)),
            )
            ->when(
                $targetType === AnnouncementTargetType::User,
                fn (Builder $q) => $q->whereKey($userId),
            )
            ->orderBy('id')
            ->get();

        return $this->dispatcher->eligibleRecipients($students);
    }
}
