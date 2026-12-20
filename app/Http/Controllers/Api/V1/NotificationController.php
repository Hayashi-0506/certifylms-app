<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\IndexRequest;
use App\Http\Resources\NotificationResource;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知 JSON API(TopBar の通知ポップオーバー用)。Sanctum SPA Cookie 認証で保護し、本人宛の通知だけを扱う。
 *
 * 通知一覧画面(NotificationController)と同じ Action を使い、レスポンスだけ JSON にする。
 * - 一覧: 新しい順に最新 20 件(全件 / 未読タブ)+ 未読件数
 * - 既読化: 本人の通知のみ(他人の通知 ID は NotificationPolicy で 403)。遷移先と最新の未読件数を返す
 * - 全件既読: 本人宛の未読をまとめて既読化し、既読化した件数と最新の未読件数を返す
 */
class NotificationController extends Controller
{
    /** ポップオーバーに出す件数(続きは /notifications のフルページで見る)。 */
    private const POPOVER_LIMIT = 20;

    public function index(IndexRequest $request, IndexAction $action): JsonResponse
    {
        $user = $request->user();
        $notifications = $action($user, $request->tab(), self::POPOVER_LIMIT);

        return NotificationResource::collection(collect($notifications->items()))
            ->additional([
                'meta' => [
                    'tab' => $request->tab(),
                    'unread_count' => $user->unreadNotifications()->count(),
                    'has_more' => $notifications->hasMorePages(),
                ],
            ])
            ->response();
    }

    public function markAsRead(Request $request, DatabaseNotification $notification, MarkAsReadAction $action): JsonResponse
    {
        $this->authorize('update', $notification);

        $redirectUrl = $action($notification);

        return response()->json([
            'data' => new NotificationResource($notification->refresh()),
            'meta' => [
                'redirect_url' => $redirectUrl,
                'unread_count' => $request->user()->unreadNotifications()->count(),
            ],
        ]);
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): JsonResponse
    {
        $user = $request->user();
        $markedCount = $action($user);

        return response()->json([
            'meta' => [
                'marked_count' => $markedCount,
                'unread_count' => $user->unreadNotifications()->count(),
            ],
        ]);
    }
}
