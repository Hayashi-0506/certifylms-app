<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\UseCases\Notification\MarkAsReadAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知ポップオーバー(通知 JSON API)の通知 1 行分。
 *
 * - title / message は通知一覧画面の行(notifications/_partials/notification-row)と同じフォールバックで返す
 * - url は行クリック後の遷移先。外部 URL は返さず通知一覧へ置き換える(MarkAsReadAction と同じ判定)
 * - created_at_human は通知一覧画面と同じ diffForHumans() の相対表記(例: 3時間前)
 * - links.read は既読化 API の URL。フロントに URL を組み立てさせないために返す
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DatabaseNotification $notification */
        $notification = $this->resource;
        $data = is_array($notification->data) ? $notification->data : [];

        return [
            'id' => $notification->id,
            'notification_type' => $data['notification_type'] ?? null,
            'title' => (string) ($data['title'] ?? '通知'),
            'message' => (string) ($data['message'] ?? ($data['body_preview'] ?? '')),
            'url' => MarkAsReadAction::destinationOf($notification),
            'is_unread' => $notification->read_at === null,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
            'created_at_human' => $notification->created_at?->diffForHumans() ?? '',
            'links' => [
                'read' => route('api.v1.notifications.read', $notification),
            ],
        ];
    }
}
