<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiChatMessage>
 */
class AiChatMessageFactory extends Factory
{
    protected $model = AiChatMessage::class;

    public function definition(): array
    {
        return [
            'ai_chat_conversation_id' => AiChatConversation::factory(),
            'role' => AiChatMessageRole::User->value,
            'content' => fake()->realText(40),
            'status' => AiChatMessageStatus::Completed->value,
            'error_detail' => null,
        ];
    }

    public function in(AiChatConversation $conversation): static
    {
        return $this->state(fn () => ['ai_chat_conversation_id' => $conversation->id]);
    }

    public function fromStudent(string $content): static
    {
        return $this->state(fn () => [
            'role' => AiChatMessageRole::User->value,
            'content' => $content,
            'status' => AiChatMessageStatus::Completed->value,
        ]);
    }

    public function fromAssistant(string $content): static
    {
        return $this->state(fn () => [
            'role' => AiChatMessageRole::Assistant->value,
            'content' => $content,
            'status' => AiChatMessageStatus::Completed->value,
        ]);
    }

    /**
     * 運用観測メタデータ(受講生には表示しない)。
     */
    public function withMetadata(string $model = 'gemini-2.5-flash-lite'): static
    {
        return $this->state(fn () => [
            'model' => $model,
            'input_tokens' => 120,
            'output_tokens' => 345,
            'response_time_ms' => 1200,
        ]);
    }

    public function failed(string $errorDetail = 'HTTP 503: The model is overloaded.'): static
    {
        return $this->state(fn () => [
            'role' => AiChatMessageRole::Assistant->value,
            'content' => '',
            'status' => AiChatMessageStatus::Error->value,
            'error_detail' => $errorDetail,
        ]);
    }
}
