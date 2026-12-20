<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Certificate;
use App\Models\User;

/**
 * 修了証の認可ポリシー。
 *
 * - download: 受講生本人 / 当該資格の担当コーチ / 管理者(全件)
 *
 * 受講生は受講中・卒業のどちらでも本人の修了証を取得できる(修了証は永続資産)。
 * コーチの担当判定は certification.coaches(certification_coach_assignments 経由)で行う。
 */
class CertificatePolicy
{
    public function download(User $user, Certificate $certificate): bool
    {
        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Student => $certificate->user_id === $user->id,
            UserRole::Coach => $this->isAssignedCoach($certificate, $user),
        };
    }

    private function isAssignedCoach(Certificate $certificate, User $coach): bool
    {
        return $certificate->certification()
            ->whereHas('coaches', fn ($query) => $query->whereKey($coach->id))
            ->exists();
    }
}
