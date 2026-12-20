<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use Database\Factories\AiChatMessageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * AI 相談の発言 1 件(受講生の質問 / AI の応答)を表す Model(S-A-02)。
 *
 * AI 応答に失敗したときは status = error とし、失敗の内容(例: "HTTP 503: ...")を error_detail に残す。
 * 画面のエラー文言は error_detail の HTTP ステータスで出し分ける(message-bubble.blade.php / errorText())。
 * 運用観測メタデータ(モデル名・トークン数・応答時間)は受講生に見せないため、AiChatMessageMetric に分けて持つ。
 *
 * 関連: AiChatConversation / AiChatMessageMetric
 * scope: sentByStudentOn(User, Carbon)(その日に受講生が送った質問。1 日の送信回数の上限判定に使う)
 */
class AiChatMessage extends Model
{
    /** @use HasFactory<AiChatMessageFactory> */
    use HasFactory, HasUlids;

    public const CONTENT_MAX_LENGTH = 2000;

    protected $fillable = [
        'ai_chat_conversation_id',
        'role',
        'content',
        'status',
        'error_detail',
    ];

    protected $casts = [
        'role' => AiChatMessageRole::class,
        'status' => AiChatMessageStatus::class,
    ];

    /**
     * @return BelongsTo<AiChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiChatConversation::class, 'ai_chat_conversation_id');
    }

    /**
     * @return HasOne<AiChatMessageMetric, $this>
     */
    public function metric(): HasOne
    {
        return $this->hasOne(AiChatMessageMetric::class);
    }

    /**
     * @param Builder<AiChatMessage> $query
     */
    public function scopeSentByStudentOn(Builder $query, User $student, Carbon $day): void
    {
        $query->where('role', AiChatMessageRole::User->value)
            ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->whereHas('conversation', fn (Builder $q) => $q->where('user_id', $student->id));
    }

    /**
     * 失敗した AI 応答に出す文言。エラー時の本文が空のとき、提供 Blade(message-bubble)と同じ基準で出し分ける。
     */
    public function errorText(): string
    {
        $detail = (string) ($this->error_detail ?? '');

        return match (true) {
            str_contains($detail, '429') => 'Gemini API のリクエスト制限に達しました。1 分ほど待って再試行してください。',
            str_contains($detail, '503') || str_contains($detail, '502') || str_contains($detail, '500') => 'Gemini API が一時的に応答していません。少し待って再試行してください。',
            default => 'AI が応答できませんでした。しばらく時間をおいて再試行してください。',
        };
    }

    /**
     * 画面(JS)に返す形。運用観測メタデータは含めない。
     *
     * @return array{id: string, role: string, content: string, status: string, created_at: string|null}
     */
    public function toClientArray(): array
    {
        $content = $this->status === AiChatMessageStatus::Error && $this->content === ''
            ? $this->errorText()
            : $this->content;

        return [
            'id' => $this->id,
            'role' => $this->role->value,
            'content' => $content,
            'status' => $this->status->value,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
