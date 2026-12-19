<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;

/**
 * コーチメモの認可ポリシー。
 *
 * - viewAny / create: 当該資格の担当コーチ / 管理者。受講生は本人の受講登録でも不可
 * - update / delete: 管理者は任意のメモ、コーチは自分が作成したメモのみ(かつ担当資格の受講登録であること)
 *
 * 親の受講登録が SoftDelete 済の場合は、閲覧(一覧)を含めすべて不可。
 * `$note->enrollment` は SoftDelete 済の受講登録を解決しないため、update / delete もここで拒否される。
 * 担当判定は EnrollmentPolicy::view(certification.coaches 経由)に委ねる。
 */
class EnrollmentNotePolicy
{
    public function __construct(private readonly EnrollmentPolicy $enrollmentPolicy) {}

    public function viewAny(User $auth, Enrollment $enrollment): bool
    {
        return $this->canManageEnrollment($auth, $enrollment);
    }

    public function create(User $auth, Enrollment $enrollment): bool
    {
        return $this->canManageEnrollment($auth, $enrollment);
    }

    public function update(User $auth, EnrollmentNote $note): bool
    {
        return $this->canModify($auth, $note);
    }

    public function delete(User $auth, EnrollmentNote $note): bool
    {
        return $this->canModify($auth, $note);
    }

    private function canManageEnrollment(User $auth, Enrollment $enrollment): bool
    {
        if ($enrollment->trashed()) {
            return false;
        }

        return match ($auth->role) {
            UserRole::Admin => true,
            UserRole::Coach => $this->enrollmentPolicy->view($auth, $enrollment),
            default => false,
        };
    }

    private function canModify(User $auth, EnrollmentNote $note): bool
    {
        // コーチは他コーチ / 管理者のメモを操作できないため、受講登録を引く前に作成者で絞る
        if ($auth->role === UserRole::Coach && ! $note->isAuthoredBy($auth)) {
            return false;
        }

        $enrollment = $note->enrollment;

        return $enrollment !== null && $this->canManageEnrollment($auth, $enrollment);
    }
}
