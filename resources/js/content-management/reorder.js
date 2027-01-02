import { patchJson } from '../utils/fetch-json.js';

/**
 * 簡易 reorder: HTML5 drag-and-drop で並び替え → PATCH エンドポイントへ {ids: [...]} を送る。
 * 受講生講師向けの軽量実装で、SortableJS 等の外部依存は使わない。
 *
 * DOM フック:
 * - [data-reorder-endpoint] 一覧。配下の [data-reorder-id] をドラッグできるようにする
 * - [data-reorder-number] 各行の「#1」。保存に成功したら振り直す
 * - [data-reorder-status] 保存の結果を表示する。保存に失敗したら、最後に保存できた順へ戻す
 */
function initReorder(list) {
    const endpoint = list.dataset.reorderEndpoint;
    if (!endpoint) return;

    let savedIds = currentIds(list);
    let queue = Promise.resolve();

    const items = list.querySelectorAll('[data-reorder-id]');
    items.forEach((item) => {
        item.setAttribute('draggable', 'true');
        item.classList.add('cursor-grab');

        item.addEventListener('dragstart', (e) => {
            item.classList.add('opacity-50');
            e.dataTransfer?.setData('text/plain', item.dataset.reorderId ?? '');
        });

        item.addEventListener('dragend', () => {
            item.classList.remove('opacity-50');
            // 続けてドラッグしたときに保存の順序が入れ替わらないよう、1 件ずつ送る
            queue = queue.then(save);
        });

        item.addEventListener('dragover', (e) => {
            const dragging = list.querySelector('.opacity-50');
            if (!dragging || dragging === item) return;
            const rect = item.getBoundingClientRect();
            const after = (e.clientY - rect.top) > rect.height / 2;
            if (after) {
                item.after(dragging);
            } else {
                item.before(dragging);
            }
        });
    });

    // カードの隙間も含めて一覧全体をドロップ先にする(ドロップでブラウザがページ遷移するのも防ぐ)
    list.addEventListener('dragover', (e) => e.preventDefault());
    list.addEventListener('drop', (e) => e.preventDefault());

    async function save() {
        const ids = currentIds(list);
        if (ids.join() === savedIds.join()) return;

        showStatus('並び順を保存しています…', 'text-ink-500');

        try {
            const { message } = await patchJson(endpoint, { ids });
            savedIds = ids;
            renumber(list, savedIds);
            showStatus(message, 'text-success-700');
        } catch (e) {
            console.warn('並び替え失敗', e);
            savedIds.forEach((id) => list.append(findItem(list, id)));
            showStatus('並び順を保存できませんでした。画面を再読み込みしてから、もう一度お試しください。', 'text-danger-600');
        }
    }
}

function currentIds(list) {
    return Array.from(list.querySelectorAll('[data-reorder-id]'))
        .map((el) => el.dataset.reorderId)
        .filter(Boolean);
}

function findItem(list, id) {
    return list.querySelector(`[data-reorder-id="${id}"]`);
}

function renumber(list, ids) {
    ids.forEach((id, index) => {
        const number = findItem(list, id).querySelector('[data-reorder-number]');
        if (number) number.textContent = `#${index + 1}`;
    });
}

function showStatus(message, colorClass) {
    const status = document.querySelector('[data-reorder-status]');
    if (!status) return;

    status.classList.remove('text-ink-500', 'text-success-700', 'text-danger-600');
    status.classList.add(colorClass);
    status.textContent = message;
}

document.querySelectorAll('[data-reorder-endpoint]').forEach(initReorder);
