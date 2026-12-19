<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnrollmentNote>
 */
class EnrollmentNoteFactory extends Factory
{
    protected $model = EnrollmentNote::class;

    /**
     * 既定はコーチが書いた日常観察メモ。
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'author_id' => User::factory()->coach(),
            'body' => fake()->randomElement([
                '最近 chat の応答が遅れている。次回面談で学習時間の確保状況を確認する。',
                'Q&A でネットワーク分野(サブネット計算)に躓いていた。演習問題の解説を案内済み。',
                '模試の点数が伸びてきた。実践タームへの切り替えを検討。',
                '次回面談で目標受験日の再設定について相談したい。',
            ]),
        ];
    }

    public function forEnrollment(Enrollment $enrollment): static
    {
        return $this->state(fn () => ['enrollment_id' => $enrollment->id]);
    }

    public function byAuthor(User $author): static
    {
        return $this->state(fn () => ['author_id' => $author->id]);
    }
}
