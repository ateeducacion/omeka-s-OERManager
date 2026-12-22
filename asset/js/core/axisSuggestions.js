/**
 * The thematic axes the chosen course subjects suggest (TASK-086, ADR-0036).
 * Pure: the lists come from `search-terms`; nobody but the person adds one.
 */
import { canAddAxis } from './axisLimit.js';

/** The suggestions still worth a button: not chosen yet, and with room for one more. */
export function pendingAxes(rows, chosenIds) {
    const chosen = new Set(chosenIds.map(String));
    return canAddAxis(chosen.size) ? (rows || []).filter((row) => !chosen.has(String(row.id))) : [];
}

/** The cache key of a set of course subjects. */
export function subjectsKey(ids) {
    return [...new Set(ids.map(String))].sort().join(',');
}
