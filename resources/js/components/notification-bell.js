/**
 * トップバーの通知ベル + 通知ポップオーバー。
 *
 * 機能:
 * - ベル(data-notification-popover-trigger)クリックでポップオーバーを開閉する。開くたびに通知 JSON API から最新分を取得する
 * - 全件 / 未読タブの切り替え(未読タブに未読件数)
 * - 通知行クリックで既読化 API を呼び、返ってきた遷移先へ移動する
 * - 全件既読ボタンで未読をまとめて既読化する
 * - 既読化に応じてベルのバッジ・未読タブの件数を増減する(初期値はサーバ側で描画済みのバッジ)
 * - 外側クリック / Esc で閉じる
 *
 * 認証は Sanctum SPA Cookie 認証(同一オリジン)。最初の API 呼び出しの前に GET /sanctum/csrf-cookie で
 * XSRF-TOKEN Cookie を受け取り、更新系リクエストには X-XSRF-TOKEN ヘッダで返す。
 * CSRF トークン不一致(419)のときは Cookie を取り直して 1 回だけやり直す。
 *
 * 管理者は API の対象外(403)なので、従来どおり通知一覧(フッターリンクの遷移先)へ移動する。
 *
 * 関連: resources/views/layouts/_partials/topbar.blade.php / notifications/_partials/notification-popover.blade.php
 *       routes/api.php(/api/v1/notifications)
 */

const API_BASE = '/api/v1/notifications';
const CSRF_COOKIE_URL = '/sanctum/csrf-cookie';

const UNREAD_ROW_CLASSES = ['bg-primary-50/30'];
const PANEL_HIDDEN_CLASSES = ['opacity-0', '-translate-y-1'];

let csrfCookieReady = null;

function readCookie(name) {
    const entry = document.cookie.split('; ').find((row) => row.startsWith(`${name}=`));
    return entry ? decodeURIComponent(entry.slice(name.length + 1)) : '';
}

function ensureCsrfCookie(force = false) {
    if (force || !csrfCookieReady) {
        csrfCookieReady = fetch(CSRF_COOKIE_URL, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then((response) => {
            if (!response.ok) {
                csrfCookieReady = null;
                throw Object.assign(new Error(`HTTP ${response.status}`), { status: response.status });
            }
        });
    }
    return csrfCookieReady;
}

async function apiRequest(method, url, { retried = false } = {}) {
    await ensureCsrfCookie();

    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
        },
    });

    if (response.status === 419 && !retried) {
        await ensureCsrfCookie(true);
        return apiRequest(method, url, { retried: true });
    }

    const payload = await response.json().catch(() => null);
    if (!response.ok) {
        throw Object.assign(new Error(`HTTP ${response.status}`), { status: response.status, payload });
    }
    return payload;
}

function setupPopover(root) {
    const trigger = root.querySelector('[data-notification-popover-trigger]');
    const panel = root.querySelector('[data-notification-popover-panel]');
    if (!trigger || !panel) return;

    const badge = root.querySelector('[data-notification-popover-badge]');
    const tabs = [...panel.querySelectorAll('[data-notification-popover-tab]')];
    const unreadTabCount = panel.querySelector('[data-notification-popover-unread-count]');
    const markAllButton = panel.querySelector('[data-notification-popover-mark-all]');
    const loading = panel.querySelector('[data-notification-popover-loading]');
    const empty = panel.querySelector('[data-notification-popover-empty]');
    const items = panel.querySelector('[data-notification-popover-items]');
    const template = panel.querySelector('[data-notification-popover-row-template]');
    const footerLink = panel.querySelector('[data-notification-popover-footer-link]');

    const emptyText = empty?.textContent.trim() ?? '';
    const fullPageUrl = footerLink?.href ?? '/notifications';

    let isOpen = false;
    let currentTab = 'all';
    let requestSeq = 0;
    let busy = false;
    let unreadCount = Number.parseInt(badge?.textContent.trim() ?? '0', 10) || 0;
    if (badge?.textContent.trim() === '99+') unreadCount = 100;

    // --- 件数表示 ---------------------------------------------------------

    function renderUnreadCount(count) {
        unreadCount = Math.max(0, count);
        const label = unreadCount > 99 ? '99+' : String(unreadCount);

        if (badge) {
            badge.textContent = label;
            badge.classList.toggle('hidden', unreadCount <= 0);
        }
        trigger.setAttribute('aria-label', `通知 (${unreadCount} 件未読)`);
        if (unreadTabCount) unreadTabCount.textContent = label;
        if (markAllButton) {
            markAllButton.disabled = unreadCount <= 0;
            markAllButton.classList.toggle('opacity-50', unreadCount <= 0);
            markAllButton.classList.toggle('cursor-not-allowed', unreadCount <= 0);
        }
    }

    // --- 開閉 -------------------------------------------------------------

    function open() {
        if (isOpen) return;
        isOpen = true;
        panel.classList.remove('hidden');
        panel.style.display = 'flex';
        trigger.setAttribute('aria-expanded', 'true');
        requestAnimationFrame(() => panel.classList.remove(...PANEL_HIDDEN_CLASSES));
        load(currentTab);
    }

    function close({ focusTrigger = false } = {}) {
        if (!isOpen) return;
        isOpen = false;
        requestSeq += 1; // 読み込み中の応答は捨てる
        panel.classList.add(...PANEL_HIDDEN_CLASSES);
        panel.classList.add('hidden');
        panel.style.display = 'none';
        trigger.setAttribute('aria-expanded', 'false');
        if (focusTrigger) trigger.focus();
    }

    // --- 一覧 -------------------------------------------------------------

    function showState(state, message = emptyText) {
        loading?.classList.toggle('hidden', state !== 'loading');
        if (empty) {
            empty.textContent = message;
            empty.classList.toggle('hidden', state !== 'empty');
        }
        if (state !== 'list') items.replaceChildren();
    }

    function buildRow(notification) {
        const fragment = template.content.cloneNode(true);
        const li = fragment.querySelector('li');
        const link = fragment.querySelector('[data-notification-popover-row]');
        const dot = fragment.querySelector('[data-notification-popover-row-dot]');
        const title = fragment.querySelector('[data-notification-popover-row-title]');
        const message = fragment.querySelector('[data-notification-popover-row-message]');
        const time = fragment.querySelector('[data-notification-popover-row-time]');

        link.href = notification.url;
        link.dataset.unread = notification.is_unread ? 'true' : 'false';
        link.classList.toggle(UNREAD_ROW_CLASSES[0], notification.is_unread);
        dot?.classList.toggle('invisible', !notification.is_unread);
        dot?.setAttribute('aria-label', notification.is_unread ? '未読' : '');
        if (!notification.is_unread) title?.classList.replace('font-semibold', 'font-normal');

        title.textContent = notification.title;
        message.textContent = notification.message;
        message.classList.toggle('hidden', !notification.message);
        time.textContent = notification.created_at_human;
        if (notification.created_at) time.title = new Date(notification.created_at).toLocaleString('ja-JP');

        link.addEventListener('click', (event) => {
            // 新しいタブで開く操作(Ctrl / Cmd / 中クリック)はブラウザに任せる(既読化はしない)
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
            event.preventDefault();
            readAndGo(notification, link);
        });

        return li;
    }

    async function load(tab) {
        const seq = ++requestSeq;
        showState('loading');

        try {
            const params = new URLSearchParams({ tab });
            const payload = await apiRequest('GET', `${API_BASE}?${params}`);
            if (seq !== requestSeq) return;

            renderUnreadCount(payload.meta?.unread_count ?? unreadCount);
            const notifications = payload.data ?? [];
            if (notifications.length === 0) {
                showState('empty', tab === 'unread' ? '未読の通知はありません。' : emptyText);
                return;
            }
            showState('list');
            items.replaceChildren(...notifications.map(buildRow));
        } catch (error) {
            if (seq !== requestSeq) return;
            handleError(error, '通知を読み込めませんでした。時間をおいて再度お試しください。');
        }
    }

    function handleError(error, message) {
        if (error.status === 401) {
            // セッション切れ: 再読み込みでログイン画面へ
            window.location.reload();
            return;
        }
        if (error.status === 403) {
            // ポップオーバーの対象外(管理者): 通知一覧ページへ
            window.location.assign(fullPageUrl);
            return;
        }
        showState('empty', message);
    }

    // --- 既読化 -----------------------------------------------------------

    async function readAndGo(notification, link) {
        if (busy) return;
        busy = true;
        link.setAttribute('aria-busy', 'true');

        try {
            const payload = await apiRequest('POST', notification.links.read);
            renderUnreadCount(payload.meta?.unread_count ?? unreadCount - (notification.is_unread ? 1 : 0));
            window.location.assign(payload.meta?.redirect_url ?? notification.url);
        } catch (error) {
            busy = false;
            link.removeAttribute('aria-busy');
            if (error.status === 401 || error.status === 403) {
                handleError(error);
                return;
            }
            // 既読化できなくても遷移先は開けるようにする
            window.location.assign(notification.url);
        }
    }

    async function markAllAsRead() {
        if (busy || unreadCount <= 0) return;
        busy = true;
        markAllButton.setAttribute('aria-busy', 'true');

        try {
            const payload = await apiRequest('POST', `${API_BASE}/read-all`);
            renderUnreadCount(payload.meta?.unread_count ?? 0);
            await load(currentTab);
        } catch (error) {
            handleError(error, '既読にできませんでした。時間をおいて再度お試しください。');
        } finally {
            busy = false;
            markAllButton.removeAttribute('aria-busy');
        }
    }

    // --- イベント ---------------------------------------------------------

    function selectTab(tab) {
        currentTab = tab;
        tabs.forEach((button) => {
            button.setAttribute('aria-selected', button.dataset.notificationPopoverTab === tab ? 'true' : 'false');
        });
        load(tab);
    }

    trigger.addEventListener('click', (event) => {
        event.preventDefault();
        if (isOpen) {
            close();
        } else {
            open();
        }
    });

    tabs.forEach((button) => {
        button.addEventListener('click', () => {
            const tab = button.dataset.notificationPopoverTab;
            if (tab && tab !== currentTab) selectTab(tab);
        });
    });

    markAllButton?.addEventListener('click', markAllAsRead);

    // 外側クリックで閉じる。ユーザーピルのドロップダウンはクリックの伝播を止めるため、キャプチャ段階で拾う
    document.addEventListener(
        'click',
        (event) => {
            if (isOpen && !root.contains(event.target)) close();
        },
        true,
    );
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen) close({ focusTrigger: true });
    });

    renderUnreadCount(unreadCount);
}

export function initNotificationBell() {
    document.querySelectorAll('[data-notification-popover-root]').forEach(setupPopover);
}
