<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

/**
 * プロフィール情報(氏名 / 自己紹介 / コーチのみ固定面談 URL)の更新リクエスト。
 *
 * メールアドレス・ロール等はルールに含めないため、送信されても validated() に入らず更新されない。
 * 固定面談 URL はコーチのときだけルールに含め、受講生 / 管理者が送っても無視する。
 * コーチの固定面談 URL は面談予約時にスナップショットされるため、オンボーディングと同じく必須とする。
 */
class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:50'],
            'bio' => ['nullable', 'string', 'max:1000'],
        ];

        if ($this->user()?->role === UserRole::Coach) {
            $rules['meeting_url'] = ['required', 'string', 'url', 'max:500'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => '氏名',
            'bio' => '自己紹介',
            'meeting_url' => '固定面談 URL',
        ];
    }
}
