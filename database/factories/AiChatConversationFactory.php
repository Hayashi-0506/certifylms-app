<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AiChatConversation;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiChatConversation>
 */
class AiChatConversationFactory extends Factory
{
    protected $model = AiChatConversation::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->student()->inProgress(),
            'enrollment_id' => null,
            'section_id' => null,
            'title' => fake()->realText(20),
            'title_edited_at' => null,
            'last_message_at' => now(),
        ];
    }

    public function forStudent(User $student): static
    {
        return $this->state(fn () => ['user_id' => $student->id]);
    }

    public function forEnrollment(Enrollment $enrollment): static
    {
        return $this->state(fn () => [
            'user_id' => $enrollment->user_id,
            'enrollment_id' => $enrollment->id,
        ]);
    }

    public function forSection(Section $section): static
    {
        return $this->state(fn () => [
            'section_id' => $section->id,
            'title' => $section->title,
        ]);
    }

    public function titleEdited(): static
    {
        return $this->state(fn () => ['title_edited_at' => now()]);
    }
}
