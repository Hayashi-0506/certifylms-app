<?php

declare(strict_types=1);

namespace Tests\Unit\Lang;

use App\Enums\EnrollmentStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tests\TestCase;

/**
 * バリデーションメッセージが日本語で、ルールの意味どおりに表示されることを検証する。
 */
class ValidationMessageTest extends TestCase
{
    public function test_enum_message_is_japanese(): void
    {
        $this->assertSame('選択された ステータス は無効です。', $this->message(
            ['status' => 'xxx'],
            ['status' => Rule::enum(EnrollmentStatus::class)],
            ['status' => 'ステータス'],
        ));
    }

    public function test_exam_date_message_says_later_than_today(): void
    {
        $this->assertSame('目標受験日 は 今日 より後の日付を指定してください。', $this->message(
            ['exam_date' => now()->toDateString()],
            ['exam_date' => 'after:today'],
            ['exam_date' => '目標受験日'],
        ));
    }

    public function test_after_or_equal_today_message_is_japanese(): void
    {
        $this->assertSame('日付 は 今日 以降の日付を指定してください。', $this->message(
            ['date' => now()->subDay()->toDateString()],
            ['date' => 'after_or_equal:today'],
            ['date' => '日付'],
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $rules
     * @param array<string, string> $attributes
     */
    private function message(array $data, array $rules, array $attributes): string
    {
        return Validator::make($data, $rules, [], $attributes)->errors()->first();
    }
}
