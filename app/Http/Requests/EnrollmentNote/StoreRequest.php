<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentNote;

use App\Models\EnrollmentNote;
use Illuminate\Foundation\Http\FormRequest;

/**
 * コーチメモの追加リクエスト(受講登録詳細画面のフォーム、担当コーチ / 管理者のみ)。
 *
 * - body: 必須・2000 文字以内(画面の maxlength に合わせる。DB は text)
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [EnrollmentNote::class, $this->route('enrollment')]) ?? false;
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
            'body' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function baseAttributes(): array
    {
        return [
            'body' => 'メモ本文',
        ];
    }
}
