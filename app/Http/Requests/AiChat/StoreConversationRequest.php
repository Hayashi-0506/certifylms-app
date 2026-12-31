<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Section;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AI 相談の会話を始めるリクエスト(フル画面の「新しい相談」モーダル / フローティングウィジェット)。
 *
 * - section_id: 教材から始めたときの Section。任意・存在するもの(受講登録の有無は StoreConversationAction で判定し 403)
 * - message: 最初の質問。任意・1〜2000 文字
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
            'section_id' => ['nullable', 'ulid', 'exists:sections,id'],
            'message' => ['nullable', 'string', 'min:1', 'max:'.AiChatMessage::CONTENT_MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'section_id' => '教材',
            'message' => '最初の質問',
        ];
    }

    public function section(): ?Section
    {
        $id = $this->validated('section_id');

        return $id !== null ? Section::query()->findOrFail($id) : null;
    }
}
