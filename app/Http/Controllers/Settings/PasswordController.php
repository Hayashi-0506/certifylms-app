<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ログイン中ユーザー本人のパスワード変更 (`PUT /settings/password`)。
 *
 * Fortify 既定の `PUT /user/password` は使わず(config/fortify.php で無効)、Fortify Action の UpdateUserPassword を直接呼ぶ。
 * 検証(`updatePassword` バッグ)とハッシュ化は UpdateUserPassword が内包するため、FormRequest / UseCase Action は持たない。
 */
class PasswordController extends Controller
{
    public function update(Request $request, UpdateUserPassword $updater): RedirectResponse
    {
        $user = $request->user();

        $updater->update($user, $request->only(['current_password', 'password', 'password_confirmation']));

        // auth.session(AuthenticateSession)利用時にパスワード変更で自分のセッションが切れないよう、保持中のハッシュを更新する。
        if ($request->hasSession()) {
            $request->session()->put('password_hash_web', $user->getAuthPassword());
        }

        return redirect()
            ->route('settings.profile.edit', ['tab' => 'password'])
            ->with('success', 'パスワードを変更しました。');
    }
}
