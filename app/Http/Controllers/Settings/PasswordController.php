<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Password\UpdateRequest;
use App\UseCases\Password\UpdateAction;
use Illuminate\Http\RedirectResponse;

/**
 * ログイン中ユーザー本人のパスワード変更 (`PUT /settings/password`)。
 *
 * Fortify 既定の `PUT /user/password` は使わず(config/fortify.php で無効)、本プロジェクトの
 * FormRequest → Action の層構成で受ける。バリデーションエラーは `updatePassword` バッグに入る。
 */
class PasswordController extends Controller
{
    public function update(UpdateRequest $request, UpdateAction $action): RedirectResponse
    {
        $user = $request->user();

        $action($user, $request->validated('password'));

        // auth.session(AuthenticateSession)利用時にパスワード変更で自分のセッションが切れないよう、保持中のハッシュを更新する。
        if ($request->hasSession()) {
            $request->session()->put('password_hash_web', $user->getAuthPassword());
        }

        return redirect()
            ->route('settings.profile.edit', ['tab' => 'password'])
            ->with('success', 'パスワードを変更しました。');
    }
}
