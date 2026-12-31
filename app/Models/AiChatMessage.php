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
use Illuminate\Support\Carbon;

/**
 * AI 相談の発言 1 件(受講生の質問 / AI の応答)を表す Model(S-A-02)。
 *
 * AI 応答に失敗したときは status = error とし、失敗の内容(例: "HTTP 503: ...")を error_detail に残す。
 * 画面のエラー文言は error_detail の HTTP ステータスで出し分ける(message-bubble.blade.php / errorText())。
 * 運用観測メタデータ(model / input_tokens / output_tokens / response_time_ms / error_detail)は AI の応答だけが持つ内部記録。
 * 受講生には見せないため、画面には VISIBLE_COLUMNS だけを読み込み、JSON は toClientArray() で返す。
 *
 * 関連: AiChatConversation
 * scope: sentByStudentOn(User, Carbon)(その日に受講生が送った質問。1 日の送信回数の上限判定に使う)
 */
class AiChatMessage extends Model
{
    /** @use HasFactory<AiChatMessageFactory> */
    use HasFactory, HasUlids;

    public const CONTENT_MAX_LENGTH = 2000;

    /**
     * 受講生の画面の描画に使う列。error_detail はエラー文言の出し分けにだけ使い、そのままは表示しない。
     *
     * @var list<string>
     */
    public const VISIBLE_COLUMNS = [
        'id',
        'ai_chat_conversation_id',
        'role',
        'content',
        'status',
        'error_detail',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'ai_chat_conversation_id',
        'role',
        'content',
        'status',
        'model',
        'input_tokens',
        'output_tokens',
        'response_time_ms',
        'error_detail',
    ];

    protected $casts = [
        'role' => AiChatMessageRole::class,
        'status' => AiChatMessageStatus::class,
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'response_time_ms' => 'integer',
    ];

    /**
     * @return BelongsTo<AiChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiChatConversation::class, 'ai_chat_conversation_id');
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
