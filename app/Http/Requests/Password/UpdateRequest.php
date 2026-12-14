<?php

declare(strict_types=1);

namespace App\Http\Requests\Password;

use App\Actions\Fortify\PasswordValidationRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * パスワード変更リクエスト。現在のパスワードの一致確認と、新パスワードの強度・確認入力をチェックする。
 *
 * 新パスワードのルールは Fortify の各 Action と共通の PasswordValidationRules(Password::default() + confirmed)を使う。
 * エラーは提供済み Blade に合わせて `updatePassword` バッグに入れる。
 */
class UpdateRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * @var string
     */
    protected $errorBag = 'updatePassword';

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $this->passwordRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'current_password' => '現在のパスワード',
            'password' => '新しいパスワード',
        ];
    }
}
