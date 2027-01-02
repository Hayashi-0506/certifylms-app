<?php

declare(strict_types=1);

namespace App\Http\Requests\Plan;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * プラン新規作成リクエスト。`status` は受け付けず、StoreAction が必ず下書きで作成する。
 *
 * 入力範囲は画面のヒント表示と DB 定義に合わせる:
 * - name: 100 文字(plans.name = varchar(100))
 * - description: 2000 文字(画面の maxlength)
 * - duration_days: 1〜3650 日(画面ヒント。unsignedSmallInteger)
 * - default_meeting_quota: 0〜1000 回(画面ヒント。unsignedSmallInteger)
 * - sort_order: 0 以上(業務上の上限は設けない。DB の型 unsignedInteger に入らない値だけを弾く)
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Plan::class) ?? false;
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
     * Store / Update 共通のルール。
     *
     * @return array<string, array<int, mixed>>
     */
    public static function baseRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'default_meeting_quota' => ['required', 'integer', 'min:0', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function baseAttributes(): array
    {
        return [
            'name' => 'プラン名',
            'description' => '説明',
            'duration_days' => '受講期間(日)',
            'default_meeting_quota' => '初期付与面談回数',
            'sort_order' => '並び順',
        ];
    }
}
