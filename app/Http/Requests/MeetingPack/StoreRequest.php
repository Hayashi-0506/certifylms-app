<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingPack;

use App\Models\MeetingPack;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 面談パック新規作成リクエスト。`status` は受け付けず、StoreAction が必ず下書きで作成する。
 *
 * 入力範囲は画面のヒント表示と DB 定義に合わせる:
 * - name: 100 文字(meeting_packs.name = varchar(100))
 * - description: 2000 文字(画面の maxlength)
 * - meeting_count: 1〜100 回(unsignedSmallInteger)
 * - price: 0〜1,000,000 円(unsignedInteger)
 * - stripe_price_id: 255 文字(varchar(255))
 * - sort_order: 0 以上(業務上の上限は設けない。DB の型 unsignedInteger に入らない値だけを弾く)
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', MeetingPack::class) ?? false;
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
            'meeting_count' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['required', 'integer', 'min:0', 'max:1000000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function baseAttributes(): array
    {
        return [
            'name' => 'SKU 名',
            'description' => '説明',
            'meeting_count' => '面談回数',
            'price' => '価格',
            'stripe_price_id' => 'Stripe Price ID',
            'sort_order' => '並び順',
        ];
    }
}
