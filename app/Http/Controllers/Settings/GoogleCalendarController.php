<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Exceptions\GoogleCalendar\GoogleCalendarConnectFailedException;
use App\Http\Controllers\Controller;
use App\UseCases\GoogleCalendar\ConnectAction;
use App\UseCases\GoogleCalendar\DisconnectAction;
use App\UseCases\GoogleCalendar\StartConnectAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * コーチの Google カレンダー連携(OAuth 2.0 認可コードフロー)の HTTP エントリポイント。
 *
 * - connect: コーチの ID と戻り先を入れた state を付けて、Google の同意画面へ送る
 * - callback: Google から戻ってきた state / code を ConnectAction で検証し、連携情報を保存する。
 *   state 不一致・refresh_token なしは 400(GoogleOAuthException)で、何も保存しない
 * - destroy: 連携を解除する
 *
 * `role:coach` middleware で他ロールは 403。操作対象は常にログイン中のコーチ本人。
 */
class GoogleCalendarController extends Controller
{
    public function connect(Request $request, StartConnectAction $action): RedirectResponse
    {
        return redirect()->away($action($request->user(), $request->query('redirect_path')));
    }

    public function callback(Request $request, ConnectAction $action): RedirectResponse
    {
        try {
            $redirectPath = $action($request->user(), $request->query('state'), $request->query('code'));
        } catch (GoogleCalendarConnectFailedException $e) {
            return redirect($e->redirectPath)->with('error', $e->getMessage());
        }

        return redirect($redirectPath)->with('success', 'Google カレンダーと連携しました。');
    }

    public function destroy(Request $request, DisconnectAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()
            ->route('settings.availability.index')
            ->with('success', 'Google カレンダーとの連携を解除しました。');
    }
}
