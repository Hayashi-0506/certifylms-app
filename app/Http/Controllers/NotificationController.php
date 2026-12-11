<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Notification\IndexRequest;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

/**
 * アプリ内通知の一覧・既読化 Controller(認証ユーザー共通、本人宛の通知のみ)。
 * 入口はサイドバーの「通知」項目。
 */
class NotificationController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        $user = $request->user();
        $tab = $request->tab();

        return view('notifications.index', [
            'notifications' => $action($user, $tab),
            'unreadCount' => $user->unreadNotifications()->count(),
            'tab' => $tab,
        ]);
    }

    public function markAsRead(DatabaseNotification $notification, MarkAsReadAction $action): RedirectResponse
    {
        $this->authorize('update', $notification);

        return redirect()->to($action($notification));
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): RedirectResponse
    {
        $count = $action($request->user());

        return redirect()
            ->route('notifications.index')
            ->with('success', $count > 0 ? "{$count} 件の通知を既読にしました。" : '未読の通知はありません。');
    }
}
