<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentNote;

use Illuminate\Foundation\Http\FormRequest;

/**
 * コーチメモの編集リクエスト(作成者本人 / 管理者のみ)。本文だけを更新する。ルールは StoreRequest と共通。
 * 受講登録・作成者は rules に含めないため、送られても無視される。
 */
class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('note')) ?? false;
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
