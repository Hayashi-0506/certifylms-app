<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentGoal;

use App\Models\EnrollmentGoal;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 個人目標の追加リクエスト(受講登録詳細画面のフォーム、受講生本人のみ)。
 *
 * 入力範囲は画面と DB 定義に合わせる:
 * - title: 必須・100 文字(enrollment_goals.title = varchar(100)、画面の maxlength)
 * - description: 任意・1000 文字(画面の maxlength)
 * - target_date: 任意・有効な日付。過去日も可(過去の目標を後から記録できるように、未来日の制約は付けない)
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [EnrollmentGoal::class, $this->route('enrollment')]) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return self::baseRules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return self::baseAttributes();
    }

    /**
     * 追加 / 編集 共通のルール。
     *
     * @return array<string, array<int, mixed>>
     */
    public static function baseRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'target_date' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function baseAttributes(): array
    {
        return [
            'title' => '目標',
            'description' => '詳細',
            'target_date' => '目標期日',
        ];
    }
}
