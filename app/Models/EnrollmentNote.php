<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EnrollmentNoteFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 受講登録(Enrollment)配下のコーチメモ。担当コーチ / 管理者が面談以外の日常観察を時系列に残す業務記録。
 *
 * - 閲覧: 担当コーチ(他コーチのメモも含む) / 管理者。受講生本人には一切見せない
 * - 編集 / 削除: 作成者本人(担当コーチである間) / 管理者。削除は物理削除で履歴を残さない
 *
 * 親の受講登録が SoftDelete された場合はメモを残したまま、一覧・操作の対象から外す(EnrollmentNotePolicy)。
 *
 * 関連: Enrollment / User(author)
 */
class EnrollmentNote extends Model
{
    /** @use HasFactory<EnrollmentNoteFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'enrollment_id',
        'author_id',
        'body',
    ];

    /**
     * 親の受講登録。SoftDelete 済の受講登録は解決しない(= 操作不可の判定に使う)。
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * 作成者(コーチ / 管理者)。退会等で SoftDelete されたユーザーも名前を表示できるよう含める。
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }

    public function isAuthoredBy(User $user): bool
    {
        return $this->author_id !== null && $this->author_id === $user->id;
    }
}
