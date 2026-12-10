<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\QaReplyFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 質問掲示板スレッドへの回答。受講生・コーチが投稿する(管理者は投稿不可)。テキストのみ、ネストなし、物理削除のみ。
 *
 * 関連: QaThread / User(回答者)
 */
class QaReply extends Model
{
    /** @use HasFactory<QaReplyFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'qa_thread_id',
        'user_id',
        'body',
    ];

    /**
     * 回答の追加・編集でスレッドの updated_at(一覧の「最終 ○○前」)を進める。
     *
     * @var array<int, string>
     */
    protected $touches = ['thread'];

    /**
     * @return BelongsTo<QaThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(QaThread::class, 'qa_thread_id');
    }

    /**
     * 回答者。退会(SoftDelete)済ユーザーの回答も名前を表示するため withTrashed で引く。
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function isAuthoredBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }
}
