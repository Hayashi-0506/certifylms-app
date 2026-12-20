<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AI 相談メッセージの状態。
 *
 * - 受講生の質問は保存した時点で Completed
 * - AI の応答は Pending で作り、Gemini の応答を受け取ったら Completed、失敗したら Error にする
 *
 * Error の応答は履歴に残し(何を聞いたか分かるように)、AI への入力(直近の会話)には含めない。
 */
enum AiChatMessageStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Error = 'error';
}
