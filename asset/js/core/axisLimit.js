/**
 * Thematic axes of one REA (ADR-0027 Q1, TASK-086): three at most, as
 * `RecatalogService::MAX_AXES`, which checks again. A REA catalogued before
 * the limit may have more; it can lose axes but not gain one.
 */
export const MAX_AXES = 3;

/** Whether another axis can be added to `count` already chosen. */
export function canAddAxis(count) {
    return count < MAX_AXES;
}
