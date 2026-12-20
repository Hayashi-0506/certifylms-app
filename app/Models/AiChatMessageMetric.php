<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AI 応答 1 回分の運用観測メタデータ(S-A-02)。受講生には表示しない内部記録。
 *
 * 成功・失敗どちらも記録する。失敗時は upstream_status(Gemini が返した HTTP ステータス。通信できなかったときは null)を持ち、
 * トークン数は null になる。
 *
 * 関連: AiChatMessage(AI 応答)
 */
class AiChatMessageMetric extends Model
{
    use HasUlids;

    protected $fillable = [
        'ai_chat_message_id',
        'model',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'response_time_ms',
        'finish_reason',
        'upstream_status',
    ];

    protected $casts = [
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'total_tokens' => 'integer',
        'response_time_ms' => 'integer',
        'upstream_status' => 'integer',
    ];

    /**
     * @return BelongsTo<AiChatMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(AiChatMessage::class, 'ai_chat_message_id');
    }
}
