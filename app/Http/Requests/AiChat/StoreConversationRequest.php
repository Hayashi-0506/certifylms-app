<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use App\Enums\ContentStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Section;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AI 相談の会話を始めるリクエスト(フル画面の「新しい相談」モーダル / フローティングウィジェット)。
 *
 * - source: 呼び出し元(widget / full-screen)。任意
 * - section_id: 教材から始めたときの Section。受講生に公開中(Section / Chapter / Part がすべて公開)のものだけ
 * - message: 最初の質問。任意・2000 文字以内
 */
class StoreConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', AiChatConversation::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'source' => ['nullable', 'string', 'in:widget,full-screen'],
            'section_id' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->visibleSection($value) === null) {
                    $fail('指定された教材は存在しないか、公開されていません。');
                }
            }],
            'message' => ['nullable', 'string', 'max:'.AiChatMessage::CONTENT_MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'source' => '呼び出し元',
            'section_id' => '教材',
            'message' => '最初の質問',
        ];
    }

    public function section(): ?Section
    {
        return $this->visibleSection($this->validated('section_id'));
    }

    private function visibleSection(mixed $id): ?Section
    {
        if (! is_string($id) || $id === '') {
            return null;
        }

        return Section::query()
            ->whereKey($id)
            ->where('status', ContentStatus::Published->value)
            ->whereHas('chapter', fn ($q) => $q->where('status', ContentStatus::Published->value)
                ->whereHas('part', fn ($q) => $q->where('status', ContentStatus::Published->value)))
            ->first();
    }
}
