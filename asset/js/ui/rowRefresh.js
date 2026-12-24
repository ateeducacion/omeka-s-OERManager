/**
 * TASK-094: when the drawer leaves a REA that was changed in it, its row shows
 * the change. The server renders the row (`row` or `my-proposals-row`) with the
 * same template and columns as the page, so no markup is duplicated here.
 *
 * Whoever writes from the drawer calls `announceChange()`; the row is asked for
 * once, when the drawer closes (button or Escape: the core triggers
 * `o:sidebar-closed` for both) or another row opens («Siguiente» clicks it too).
 * An answer that arrives when the drawer has already left the REA asks for it at once.
 * Nothing changed, nothing requested.
 */
import { createChangedRows, rowRequestUrl } from '../core/changedRows.js';

const REA_CHANGED = 'oer:rea-changed';
const TABLE = '#oer-master-view-table';
/** What the page knows about a row and the server does not. */
const KEPT_CLASSES = ['is-selected', 'oer-row-done', 'oer-row-open', 'oer-just-saved'];

export function announceChange(itemId) {
    document.dispatchEvent(new CustomEvent(REA_CHANGED, { detail: { itemId } }));
}

function rowOf(itemId) {
    return document.querySelector(`${TABLE} tr[data-resource-id="${itemId}"]`);
}

/** The row in the answer, or null: an expired session answers the login page with a 200. */
function parseRow(html, itemId) {
    const template = document.createElement('template');
    template.innerHTML = html;
    return template.content.querySelector(`tr[data-resource-id="${itemId}"]`);
}

function setNote(row, text) {
    row.querySelectorAll('.oer-row-note').forEach((old) => old.remove());
    const title = row.querySelector('.oer-title-cell .oer-open-drawer') || row.querySelector('td a');
    if (!title) {
        return;
    }
    const note = document.createElement('span');
    note.className = 'oer-row-note';
    note.textContent = Omeka.jsTranslate(text);
    title.after(note);
}

/** The heading tablesaw adds to each cell on load, for the stacked table of a narrow screen. */
function copyCellLabels(from, to) {
    Array.from(to.cells).forEach((cell, index) => {
        const label = from.cells[index]?.querySelector('.tablesaw-cell-label');
        if (!label) {
            return;
        }
        const content = document.createElement('span');
        content.className = 'tablesaw-cell-content';
        content.append(...cell.childNodes);
        cell.append(label.cloneNode(true), ' ', content);
    });
}

/** The control of the new row that stands for the focused one of the old, if any. */
function focusTarget(old, fresh) {
    const active = document.activeElement;
    if (!old.contains(active)) {
        return null;
    }
    const same = active.classList.contains('oer-row-select') ? fresh.querySelector('.oer-row-select') : null;
    return same || fresh.querySelector('.oer-open-drawer') || fresh.querySelector('a');
}

function replaceRow(old, fresh) {
    KEPT_CLASSES.forEach((name) => fresh.classList.toggle(name, old.classList.contains(name)));
    const was = old.querySelector('.oer-row-select');
    const now = fresh.querySelector('.oer-row-select');
    if (was && now) {
        now.checked = was.checked;
    }
    copyCellLabels(old, fresh);
    // It stays in its place: a row that vanished would look like a lost REA.
    if ('0' === fresh.dataset.matchesFilter) {
        fresh.classList.add('oer-row-unmatched');
        setNote(fresh, 'Ya no cumple el filtro');
    }
    const focus = focusTarget(old, fresh);
    old.replaceWith(fresh);
    if (focus) {
        focus.focus({ preventScroll: true });
    }
}

export function initRowRefresh(config) {
    const panel = document.getElementById('oer-detail-sidebar');
    if (!panel || !config.rowUrl) {
        return;
    }
    const changed = createChangedRows();
    // The REA the drawer stays on, or null when it is closed.
    let openId = null;
    // The last request of each row: an earlier answer that arrives late is dropped.
    const latest = new Map();

    function refresh(itemId) {
        if (!rowOf(itemId)) {
            return;
        }
        const turn = (latest.get(itemId) || 0) + 1;
        latest.set(itemId, turn);
        fetch(rowRequestUrl(config.rowUrl, window.location.search, itemId), {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then((response) => (response.ok ? response.text() : ''))
            .catch(() => '')
            .then((html) => {
                const row = rowOf(itemId);
                if (!row || latest.get(itemId) !== turn) {
                    return;
                }
                const fresh = parseRow(html, itemId);
                if (fresh) {
                    replaceRow(row, fresh);
                    return;
                }
                row.classList.add('oer-row-outdated');
                setNote(row, 'Puede no estar al día: recarga la página');
            });
    }

    function refreshLeft() {
        changed.take(openId).forEach(refresh);
    }

    document.addEventListener(REA_CHANGED, (event) => {
        changed.mark(event.detail.itemId);
        refreshLeft();
    });
    $(panel).on('o:sidebar-closed', () => {
        openId = null;
        refreshLeft();
    });
    document.addEventListener('click', (event) => {
        const opener = event.target.closest('.oer-open-drawer');
        if (opener) {
            openId = opener.dataset.itemId;
            refreshLeft();
        }
    });
}
