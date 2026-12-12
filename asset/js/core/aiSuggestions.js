/**
 * TASK-068 option 2: «Más sugerencias de la IA». After the knowledge items and
 * criteria the AI proposes (marked in the tree), up to 10 more, most likely
 * first. Only their order is shown: Jev's P(yes) is not calibrated, so no
 * percentage is promised (owner, 2026-12-11).
 */

export const SUGGESTION_TERMS = Object.freeze(['lrmi:teaches', 'lrmi:assesses']);
export const MAX_SUGGESTIONS = 10;

const ID = /^[1-9][0-9]*$/;

/** Untrusted payload → {term: [id as string]}, knowledge and criteria only. */
export function normalizeSuggestions(raw) {
    const out = {};
    if (!raw || 'object' !== typeof raw) {
        return out;
    }
    SUGGESTION_TERMS.forEach((term) => {
        if (!Array.isArray(raw[term])) {
            return;
        }
        const ids = [];
        raw[term].forEach((value) => {
            const id = null == value ? '' : String(value).trim();
            if (ID.test(id) && !ids.includes(id) && ids.length < MAX_SUGGESTIONS) {
                ids.push(id);
            }
        });
        if (ids.length) {
            out[term] = ids;
        }
    });
    return out;
}

function index(nodes, byId) {
    (nodes || []).forEach((node) => {
        if (node.selectable) {
            byId.set(String(node.id), node);
        }
        index(node.children, byId);
    });
    return byId;
}

/**
 * The suggested leaves found in one subject's tree view (leafTreeModel
 * `treeViews` nodes), in suggestion order, with their check state.
 */
export function suggestionRows(nodes, ids) {
    const byId = index(nodes, new Map());
    const rows = [];
    (ids || []).forEach((id) => {
        const node = byId.get(String(id));
        if (node) {
            rows.push({
                id: String(node.id),
                title: String(node.title || ''),
                notation: String(node.notation || ''),
                text: String(node.definition || node.title || ''),
                checked: !!node.checked
            });
        }
    });
    return rows;
}
