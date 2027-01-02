<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Enrollment;
use App\Models\Section;

/**
 * AI 相談で Gemini に渡す入力(システムプロンプト + 直近の会話)を組み立てる。
 *
 * - 文脈の自動付与: 資格名(会話の受講登録。無ければ受講生の既定の資格)と、教材から始めた会話なら閲覧中の
 *   Part / Chapter / Section の見出し(番号 + タイトル。番号は title に含まれる)をシステムプロンプトの後ろに添える。
 *   資格の決め方は、会話ヘッダの表示(ai-chat/_partials/context-badges.blade.php)と同じで、学習中 / 修了のものだけ
 * - 教材の本文は渡さない(RAG・本文埋め込みは、外部 API の無料枠を圧迫するため見送り)
 * - 直近の会話: 応答に成功したやり取り(質問 + AI 応答の組)だけを、新しい方から history_limit 件まで引き継ぐ。
 *   AI 応答に失敗した質問は引き継がない(同じ内容を送り直したときに二重にならないように)
 */
final class AiChatPromptBuilder
{
    public function systemInstruction(AiChatConversation $conversation): string
    {
        $base = trim((string) config('ai-chat.system_prompt'));
        $context = $this->contextLines($conversation);

        return $base."\n\n## 受講生の学習コンテキスト\n".implode("\n", $context);
    }

    /**
     * @return list<array{role: 'user'|'model', text: string}>
     */
    public function contents(AiChatConversation $conversation, AiChatMessage $question): array
    {
        $previous = $conversation->messages()
            ->where('id', '<', $question->id)
            ->get()
            ->values();

        $history = [];
        foreach ($previous as $i => $message) {
            $next = $previous->get($i + 1);
            if ($message->role === AiChatMessageRole::User
                && $next !== null
                && $next->role === AiChatMessageRole::Assistant
                && $next->status === AiChatMessageStatus::Completed) {
                $history[] = ['role' => 'user', 'text' => $message->content];
                $history[] = ['role' => 'model', 'text' => $next->content];
            }
        }

        $limit = max(0, (int) config('ai-chat.history_limit', 20));
        $history = $limit === 0 ? [] : array_slice($history, -$limit);
        // 先頭が AI の応答にならないよう、やり取りの組の途中で切れたら 1 件落とす
        if ($history !== [] && $history[0]['role'] === 'model') {
            array_shift($history);
        }

        $history[] = ['role' => 'user', 'text' => $question->content];

        return array_values($history);
    }

    /**
     * 会話の文脈となる受講登録(learning / passed のみ)。会話に無ければ受講生の既定の資格を使う。
     */
    public function enrollmentFor(AiChatConversation $conversation): ?Enrollment
    {
        $enrollment = $conversation->enrollment ?? $conversation->user?->defaultEnrollment;

        return $enrollment !== null && in_array($enrollment->status, [EnrollmentStatus::Learning, EnrollmentStatus::Passed], true)
            ? $enrollment
            : null;
    }

    /**
     * @return list<string>
     */
    private function contextLines(AiChatConversation $conversation): array
    {
        $lines = [];

        $enrollment = $this->enrollmentFor($conversation);
        $certificationName = $enrollment?->certification?->name;
        $section = $this->sectionFor($conversation, $enrollment);

        $lines[] = $certificationName !== null
            ? "- 受講生が目指している資格: {$certificationName}"
            : '- 受講生が目指している資格: (特定の資格に限らない全般の相談)';

        if ($section !== null) {
            $lines[] = '- 受講生がいま読んでいる教材: '
                .$section->chapter->part->title.' > '.$section->chapter->title.' > '.$section->title;
            $lines[] = '- 渡しているのは教材の見出しだけです(本文は含みません)。この見出しの学習範囲を踏まえて回答してください。';
        }

        return $lines;
    }

    /**
     * 文脈に添える Section。その教材の資格が学習中 / 修了でなくなっていたら(受講登録の取消・学習中止)、または公開停止中なら添えない。
     */
    private function sectionFor(AiChatConversation $conversation, ?Enrollment $enrollment): ?Section
    {
        $section = $conversation->section;
        if ($section === null || $enrollment === null) {
            return null;
        }

        $section->loadMissing('chapter.part.certification');
        $part = $section->chapter->part;

        return $part->certification_id === $enrollment->certification_id && $part->certification->isPublished() ? $section : null;
    }
}
