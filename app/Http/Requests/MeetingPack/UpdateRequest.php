<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingPack;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 面談パック更新リクエスト。基本情報のみ更新し、`status` は状態遷移用エンドポイント(publish / archive / unarchive)で行う
 * (rules に含めないため送られても validated() に入らない)。ルールは StoreRequest と共通。
 */
class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('plan')) ?? false;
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
