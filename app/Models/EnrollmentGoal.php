<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EnrollmentGoalFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 受講登録(Enrollment)配下の個人学習目標。受講生本人のみが作成・編集・削除・達成マークでき、
 * 担当コーチ / 管理者は受講登録詳細画面で閲覧のみ行う。
 *
 * 達成状態は achieved_at(NULL = 未達成)の 1 カラムで管理し、状態遷移履歴は持たない。物理削除のみ。
 *
 * 関連: Enrollment
 * scope: displayOrder()(未達成 → 達成済、その中で目標期日の近い順・期日未設定は末尾、同条件は新しい順)
 */
class EnrollmentGoal extends Model
{
    /** @use HasFactory<EnrollmentGoalFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'enrollment_id',
        'title',
        'description',
        'target_date',
        'achieved_at',
    ];

    protected $casts = [
        'target_date' => 'date',
        'achieved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function isAchieved(): bool
    {
        return $this->achieved_at !== null;
    }

    /**
     * 達成状況が分かりやすい表示順。受講登録詳細の一覧とダッシュボードの目標タイムラインで共通に使う。
     *
     * @param Builder<EnrollmentGoal> $query
     *
     * @return Builder<EnrollmentGoal>
     */
    public function scopeDisplayOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw('enrollment_goals.achieved_at IS NOT NULL')
            ->orderByRaw('enrollment_goals.target_date IS NULL')
            ->orderBy('enrollment_goals.target_date')
            ->orderByDesc('enrollment_goals.created_at')
            ->orderByDesc('enrollment_goals.id');
    }
}
