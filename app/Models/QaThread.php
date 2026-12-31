<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use Database\Factories\QaThreadFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 質問掲示板のスレッド(質問 1 件)。資格単位で公開され、他受講生・担当コーチが閲覧 / 回答する。
 *
 * テキストのみ(添付非対応)、物理削除のみ。回答が付いているスレッドは削除できない(qa_replies.qa_thread_id は restrictOnDelete。
 * 管理者のモデレーション削除も「回答を削除 → スレッドを削除」の 2 段階で行う)。
 *
 * 関連: Certification / User(投稿者 = 受講生) / QaReply(回答)
 * scope: visibleTo(User)(admin = 全件 / coach = 担当かつ公開中資格 / student = 公開中資格) / status(?QaThreadStatus) /
 *        forCertification(?string) / keyword(?string)(タイトル・本文・配下の回答本文の OR 部分一致)
 */
class QaThread extends Model
{
    /** @use HasFactory<QaThreadFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'certification_id',
        'user_id',
        'title',
        'body',
        'status',
        'resolved_at',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected $casts = [
        'status' => QaThreadStatus::class,
        'resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Certification, $this>
     */
    public function certification(): BelongsTo
    {
        return $this->belongsTo(Certification::class);
    }

    /**
     * 投稿者。退会(SoftDelete)済ユーザーの投稿も名前を表示するため withTrashed で引く。
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * 配下の回答。表示順(投稿順)は取得側(QaThread\ShowAction)で指定する。
     *
     * @return HasMany<QaReply, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(QaReply::class);
    }

    public function isAuthoredBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function isResolved(): bool
    {
        return $this->status === QaThreadStatus::Resolved;
    }

    /**
     * 閲覧者ロールに応じて閲覧可能なスレッドに絞り込む。
     *
     * - admin: 全資格(公開停止中を含む)
     * - coach: 担当資格 かつ 公開中資格
     * - student: 公開中資格すべて(受講登録の有無は問わない)
     */
    public function scopeVisibleTo(Builder $query, User $viewer): Builder
    {
        return match ($viewer->role) {
            UserRole::Admin => $query,
            UserRole::Coach => $query->whereHas(
                'certification',
                fn (Builder $q) => $q->where('status', CertificationStatus::Published->value)->assignedTo($viewer),
            ),
            UserRole::Student => $query->whereHas(
                'certification',
                fn (Builder $q) => $q->where('status', CertificationStatus::Published->value),
            ),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function scopeStatus(Builder $query, ?QaThreadStatus $status): Builder
    {
        if ($status === null) {
            return $query;
        }

        return $query->where('status', $status->value);
    }

    public function scopeForCertification(Builder $query, ?string $certificationId): Builder
    {
        if ($certificationId === null || $certificationId === '') {
            return $query;
        }

        return $query->where('certification_id', $certificationId);
    }

    /**
     * タイトル・本文・配下の回答本文のいずれかに部分一致するスレッドに絞り込む(3 つは OR、他の scope とは AND)。
     * OR 条件は 1 つの where グループに閉じ込め、status / forCertification / visibleTo の条件を崩さないようにする。
     * LIKE のワイルドカード(% _)は利用者入力として文字どおりに扱う。
     * エスケープ文字は MySQL / SQLite の両方で同じ意味になる `!` を ESCAPE 句で明示する。
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = $keyword === null ? '' : trim($keyword);

        if ($keyword === '') {
            return $query;
        }

        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';

        return $query->where(
            fn (Builder $q) => $q
                ->whereRaw("qa_threads.title LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("qa_threads.body LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas(
                    'replies',
                    fn (Builder $r) => $r->whereRaw("qa_replies.body LIKE ? ESCAPE '!'", [$pattern]),
                ),
        );
    }
}
