<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentGoal;

use App\Models\EnrollmentGoal;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 個人目標の編集リクエスト(受講生本人のみ)。タイトル / 詳細 / 目標期日を更新する。ルールは StoreRequest と共通。
 * 達成状態は達成マーク / 達成解除のエンドポイントで変更する(rules に含めないため送られても無視される)。
 *
 * 目標期日の「過去日不可」は、期日を変更したときだけ適用する。登録後に期日が過ぎた目標でも、
 * 期日はそのままでタイトルや詳細だけを直せるようにするため(期日を別の過去日へ変えることはできない)。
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
        $rules = StoreRequest::baseRules();

        $goal = $this->route('goal');
        $current = $goal instanceof EnrollmentGoal ? $goal->target_date?->toDateString() : null;

        if ($current !== null && $this->input('target_date') === $current) {
            $rules['target_date'] = array_values(array_filter(
                $rules['target_date'],
                fn ($rule) => $rule !== StoreRequest::notPastRule(),
            ));
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return StoreRequest::baseAttributes();
    }
}
