<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\AiChatConversationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 受講生 1 人の AI 相談の会話 1 件を表す Model(S-A-02)。
 *
 * 文脈: section_id があれば「教材から始めた会話」、enrollment_id があれば「その資格についての会話」。
 * どちらも無ければ「全般相談」。文脈は会話を作った時点で決まり、AI への入力を組み立てるときに使う。
 * title_edited_at が入った会話(受講生がタイトルを手で直した会話)は、AI による自動タイトル付けをしない。
 *
 * 関連: User(オーナーの受講生) / Enrollment / Section / AiChatMessage
 */
class AiChatConversation extends Model
{
    /** @use HasFactory<AiChatConversationFactory> */
    use HasFactory, HasUlids;

    public const TITLE_MAX_LENGTH = 100;

    public const DEFAULT_TITLE = '新しい相談';

    protected $fillable = [
        'user_id',
        'enrollment_id',
        'section_id',
        'title',
        'title_edited_at',
        'last_message_at',
    ];

    protected $casts = [
        'title_edited_at' => 'datetime',
        'last_message_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * 発言順(ULID は同じミリ秒内でも単調増加するため、id 順 = 作成順)。
     *
     * @return HasMany<AiChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class)->orderBy('id');
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function isTitleEditedByOwner(): bool
    {
        return $this->title_edited_at !== null;
    }
}
