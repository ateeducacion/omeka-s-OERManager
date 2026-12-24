/**
 * Which REA the drawer has changed and not yet repainted in the table
 * (TASK-094). Pure: no DOM and no network, so `node --test` covers it;
 * `ui/rowRefresh.js` applies it to the page.
 */

export function createChangedRows() {
    const changed = new Set();
    return {
        mark(itemId) {
            if (itemId) {
                changed.add(String(itemId));
            }
        },
        /**
         * The REA to repaint now, forgotten as they are handed over.
         * @param {string|number|null} openId the REA the drawer stays on: it waits
         */
        take(openId = null) {
            const ids = Array.from(changed).filter((id) => id !== String(openId));
            ids.forEach((id) => changed.delete(id));
            return ids;
        }
    };
}

/**
 * The URL of one row. It carries the page's own filters, so the server can say
 * whether the REA still matches them.
 * @param {string} base
 * @param {string} search `location.search`
 * @param {string|number} itemId
 */
export function rowRequestUrl(base, search, itemId) {
    const params = new URLSearchParams(search);
    params.delete('page');
    params.set('id', String(itemId));
    return `${base}?${params.toString()}`;
}
