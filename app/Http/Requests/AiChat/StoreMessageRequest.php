<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use App\Models\AiChatMessage;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AI 相談のメッセージ送信リクエスト(会話オーナーのみ)。
 *
 * - content: 必須・2000 文字以内(画面の maxlength に合わせる)
 */
class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('sendMessage', $this->route('conversation')) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:'.AiChatMessage::CONTENT_MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'content' => '質問',
        ];
    }
}
