<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\EnrollmentStatus;
use App\Exceptions\AiChat\DailyLimitExceededException;
use App\Models\AiChatConversation;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * AI 相談の会話を始める Action(S-A-02)。
 *
 * - 教材(Section)から始めた場合: 同じ Section の会話がすでにあれば、新しく作らずに最後に使った会話を再開する
 *   (同じ教材の会話を乱立させない)。資格の文脈は、その教材の資格の受講登録。
 *   その資格の受講登録が学習中 / 修了でなければ、再開も含めて 403
 * - それ以外: 毎回新しい会話を作る。資格の文脈は受講生の既定の資格(学習中 / 修了のときだけ)
 * - 最初の質問があれば、続けて SendMessageAction で AI の応答まで取得する。
 *   1 日の送信回数の上限に達しているときは、会話も作らずに DailyLimitExceededException
 */
final class StoreConversationAction
{
    public function __construct(private readonly SendMessageAction $sendMessage) {}

    /**
     * @throws AccessDeniedHttpException
     * @throws DailyLimitExceededException
     */
    public function __invoke(User $student, ?Section $section, ?string $firstMessage): StoreConversationResult
    {
        $enrollment = $this->contextEnrollment($student, $section);
        if ($section !== null && $enrollment === null) {
            throw new AccessDeniedHttpException('対象の資格に受講登録していません。');
        }

        if ($section !== null && ! $section->chapter->part->certification->isPublished()) {
            throw new NotFoundHttpException('対象の教材は公開を停止しています。');
        }

        $firstMessage = $firstMessage !== null && trim($firstMessage) !== '' ? trim($firstMessage) : null;
        if ($firstMessage !== null) {
            SendMessageAction::ensureWithinDailyLimit($student);
        }

        $conversation = $section !== null ? $this->existingForSection($student, $section) : null;
        $created = $conversation === null;

        if ($conversation === null) {
            $conversation = $student->aiChatConversations()->create([
                'enrollment_id' => $enrollment?->id,
                'section_id' => $section?->id,
                'title' => $this->initialTitle($section, $firstMessage),
                'last_message_at' => now(),
            ]);
        }

        $sent = $firstMessage !== null ? ($this->sendMessage)($conversation, $firstMessage) : null;

        return new StoreConversationResult($sent?->conversation ?? $conversation, $created, $sent);
    }

    private function existingForSection(User $student, Section $section): ?AiChatConversation
    {
        return $student->aiChatConversations()
            ->where('section_id', $section->id)
            ->orderByDesc('last_message_at')
            ->first();
    }

    private function contextEnrollment(User $student, ?Section $section): ?Enrollment
    {
        $active = [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value];

        if ($section !== null) {
            $section->loadMissing('chapter.part.certification');

            return $student->enrollments()
                ->where('certification_id', $section->chapter->part->certification_id)
                ->whereIn('status', $active)
                ->first();
        }

        $default = $student->defaultEnrollment;

        return $default !== null && in_array($default->status->value, $active, true) ? $default : null;
    }

    private function initialTitle(?Section $section, ?string $firstMessage): string
    {
        $title = match (true) {
            $section !== null => $section->title,
            $firstMessage !== null => self::excerpt($firstMessage, 30),
            default => AiChatConversation::DEFAULT_TITLE,
        };

        return mb_substr($title, 0, AiChatConversation::TITLE_MAX_LENGTH);
    }

    /**
     * 最初の質問の冒頭(改行は空白にまとめる)を、AI がタイトルを付けるまでの仮タイトルにする。
     */
    private static function excerpt(string $text, int $length): string
    {
        $line = (string) preg_replace('/\s+/u', ' ', $text);

        return mb_strlen($line) > $length ? mb_substr($line, 0, $length).'…' : $line;
    }
}
