<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentGoal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 個人目標の編集リクエスト(受講生本人のみ)。タイトル / 詳細 / 目標期日を更新する。ルールは StoreRequest と共通。
 * 達成状態は達成マーク / 達成解除のエンドポイントで変更する(rules に含めないため送られても無視される)。
 */
class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('goal')) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return StoreRequest::baseRules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return StoreRequest::baseAttributes();
    }
}
