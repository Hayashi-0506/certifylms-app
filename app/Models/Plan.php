<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PlanStatus;
use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 受講プラン マスタ。duration_days(受講期間) + default_meeting_quota(初期付与面談回数) のセット。
 *
 * 価格情報は LMS 内では保持しない(決済は LMS 外で完結)。受講生招待時に Plan を指定して User.plan_* 系カラムを初期化する。
 *
 * 関連: User(plan_id) / UserPlanLog(履歴) / Admin(created_by / updated_by)
 */
class Plan extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'name',
        'description',
        'duration_days',
        'default_meeting_quota',
        'status',
        'sort_order',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected $casts = [
        'status' => PlanStatus::class,
        'duration_days' => 'integer',
        'default_meeting_quota' => 'integer',
        'sort_order' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<UserPlanLog, $this>
     */
    public function userPlanLogs(): HasMany
    {
        return $this->hasMany(UserPlanLog::class);
    }

    /**
     * @param Builder<Plan> $query
     *
     * @return Builder<Plan>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', PlanStatus::Published);
    }

    /**
     * @param Builder<Plan> $query
     *
     * @return Builder<Plan>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderByDesc('created_at');
    }

    /**
     * 公開中を先頭に並べる(それ以外の状態どうしは順位を付けない)。後ろに ordered() を続けて使う。
     *
     * @param Builder<Plan> $query
     *
     * @return Builder<Plan>
     */
    public function scopePublishedFirst(Builder $query): Builder
    {
        return $query->orderByRaw(
            'CASE WHEN plans.status = ? THEN 0 ELSE 1 END',
            [PlanStatus::Published->value],
        );
    }

    /**
     * プラン名の部分一致検索。LIKE のワイルドカード(% _)は利用者入力として文字どおりに扱う。
     *
     * @param Builder<Plan> $query
     *
     * @return Builder<Plan>
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = $keyword === null ? '' : trim($keyword);

        if ($keyword === '') {
            return $query;
        }

        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';

        return $query->whereRaw("plans.name LIKE ? ESCAPE '!'", [$pattern]);
    }

    /**
     * 「契約中」とみなすユーザー状態(招待中 / 受講中)。卒業・退会済のユーザーは含めない。
     *
     * @return list<string>
     */
    public static function contractedUserStatuses(): array
    {
        return [UserStatus::Invited->value, UserStatus::InProgress->value];
    }

    /**
     * 受講者(users.plan_id)が紐づいているか。
     * 退会(SoftDelete)済・卒業済のユーザーも含める(users.plan_id の FK が restrictOnDelete のため)。
     */
    public function hasLinkedUsers(): bool
    {
        return $this->users()->withTrashed()->exists();
    }
}
