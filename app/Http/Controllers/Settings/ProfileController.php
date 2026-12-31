<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateRequest;
use App\UseCases\Availability\IndexAction as AvailabilityIndexAction;
use App\UseCases\Profile\UpdateAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 全ロール共通のプロフィール設定画面 (`/settings/profile`)。
 *
 * 操作対象は常にログイン中の本人(URL にユーザー ID を含めない)ため、他人の情報は構造的に更新できない。
 * タブ(プロフィール / パスワード / コーチのみ面談設定)の切替は Blade 側が `?tab=` クエリで行う。
 * 面談設定タブは面談設定ページ (`/settings/availability`) と同じ内容で、Google カレンダー連携後の戻り先になる。
 */
class ProfileController extends Controller
{
    public function edit(Request $request, AvailabilityIndexAction $availabilities): View
    {
        $user = $request->user();

        return view('settings.profile', [
            'user' => $user,
            'availabilities' => $user->role === UserRole::Coach ? $availabilities($user) : collect(),
        ]);
    }

    public function update(UpdateRequest $request, UpdateAction $action): RedirectResponse
    {
        $action($request->user(), $request->validated());

        return redirect()
            ->route('settings.profile.edit', ['tab' => 'profile'])
            ->with('success', 'プロフィールを更新しました。');
    }
}
