<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AnnouncementTargetType;
use Database\Factories\AnnouncementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 管理者お知らせの配信履歴。管理者が受講生集合(全受講生 / 資格指定 / ユーザー指定)へ一斉配信した 1 回分の記録。
 *
 * 配信は不可逆のため、作成後に編集・削除・再配信はしない(ルートも Policy も持たない)。
 * 受講生への配信そのものは AdminAnnouncementNotification(アプリ内通知 + メール)で行い、
 * 実際に配信した人数を dispatched_count に記録する。
 *
 * 関連: Certification(target_certification_id)/ User(target_user_id / created_by_user_id)
 */
class Announcement extends Model
{
    /** @use HasFactory<AnnouncementFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'title',
        'body',
        'target_type',
        'target_certification_id',
        'target_user_id',
        'dispatched_count',
        'dispatched_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'target_type' => AnnouncementTargetType::class,
        'dispatched_count' => 'integer',
        'dispatched_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Certification, $this>
     */
    public function targetCertification(): BelongsTo
    {
        return $this->belongsTo(Certification::class, 'target_certification_id');
    }

    /**
     * 退会(SoftDelete)後も配信履歴に宛先名を表示するため、削除済みユーザーも含める。
     *
     * @return BelongsTo<User, $this>
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id')->withTrashed();
    }

    /**
     * 配信履歴一覧の並び順(配信日時の新しい順)。
     *
     * @param Builder<Announcement> $query
     *
     * @return Builder<Announcement>
     */
    public function scopeLatestDispatched(Builder $query): Builder
    {
        return $query->orderByDesc('dispatched_at')->orderByDesc('id');
    }
}
