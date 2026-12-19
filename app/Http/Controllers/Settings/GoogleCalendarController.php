<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Http\Controllers\Controller;
use App\Http\Requests\GoogleCalendar\ConnectRequest;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\UseCases\GoogleCalendar\ConnectAction;
use App\UseCases\GoogleCalendar\DisconnectAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * コーチの Google カレンダー連携(OAuth 2.0 認可コードフロー)の HTTP エントリポイント。
 *
 * - connect: 照合用の state をセッションに保存し、Google の同意画面へ送る
 * - callback: Google から戻ってきた state をセッションの値・ログイン中のコーチと照合してから、認可コードをトークンに引き換えて保存する。
 *   照合できない(他人が始めた連携・期限切れ・改ざん等)リクエストは 403 で拒否し、何も保存しない
 * - destroy: 連携を解除する
 *
 * `role:coach` middleware で他ロールは 403。操作対象は常にログイン中のコーチ本人。
 */
class GoogleCalendarController extends Controller
{
    private const SESSION_KEY = 'google_calendar_oauth';

    public function connect(ConnectRequest $request, GoogleCalendarClient $client): RedirectResponse
    {
        $state = Str::random(40);

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'user_id' => $request->user()->id,
            'redirect_path' => $request->redirectPath(),
        ]);

        return redirect()->away($client->authorizationUrl($state));
    }

    public function callback(Request $request, ConnectAction $action): RedirectResponse
    {
        // state は 1 回限り。照合の成否にかかわらずセッションから取り除き、同じ callback URL の再利用を防ぐ
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');

        abort_unless(
            is_array($pending)
                && is_string($state)
                && hash_equals((string) $pending['state'], $state)
                && $pending['user_id'] === $request->user()->id,
            403,
            'Google カレンダー連携のリクエストを確認できませんでした。面談設定からもう一度連携してください。',
        );

        $redirect = redirect($pending['redirect_path']);

        // 同意画面で「キャンセル」された等、Google がエラーを返した
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $redirect->with('error', 'Google カレンダーとの連携をキャンセルしました。');
        }

        try {
            $action($request->user(), $code);
        } catch (GoogleCalendarException $e) {
            report($e);

            return $redirect->with(
                'error',
                'Google カレンダーと連携できませんでした。同意画面でカレンダーへのアクセスをすべて許可して、もう一度お試しください。',
            );
        }

        return $redirect->with('success', 'Google カレンダーと連携しました。');
    }

    public function destroy(Request $request, DisconnectAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()
            ->route('settings.availability.index')
            ->with('success', 'Google カレンダーとの連携を解除しました。');
    }
}
