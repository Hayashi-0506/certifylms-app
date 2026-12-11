/**
 * トップバーの通知ベル制御。
 *
 * 機能:
 * - ベル(data-notification-popover-trigger)クリックで通知一覧へ遷移する
 *
 * 背景: ベルはポップオーバーを開くボタンとしてマークアップされているが、ポップオーバー本体
 * (JSON API + JS フロント)は S-B-04 のスコープ外で未実装のため、そのままでは押しても何も起きない。
 * 遷移先はポップオーバー内フッターの「すべての通知を見る」リンク(route('notifications.index'))を使い、
 * URL を JS に直書きしない。ポップオーバー実装時はこのモジュールを置き換える。
 *
 * 関連: resources/views/layouts/_partials/topbar.blade.php / notifications/_partials/notification-popover.blade.php
 */
export function initNotificationBell() {
    document.querySelectorAll('[data-notification-popover-root]').forEach((root) => {
        const trigger = root.querySelector('[data-notification-popover-trigger]');
        const link = root.querySelector('[data-notification-popover-footer-link]');
        if (!trigger || !link?.href) return;

        trigger.addEventListener('click', (event) => {
            event.preventDefault();
            window.location.assign(link.href);
        });
    });
}
