/**
 * TASK-055 (ADR-0029): the review note of a proposal whose curricular part
 * came from the anchoring an eXeLearning package declares, not from the AI.
 * `declared` is the proposal's `declared` ({source: 'package', unresolved}),
 * live from the runner or decoded from a stored batch proposal; anything else
 * (an old proposal, a model-only one) gives no note.
 *
 * Pure: the UI (ui/aiPropose.js) renders what this returns.
 */
export const DECLARED_TEXT = 'Anclaje curricular tomado del paquete eXeLearning (iDevice LOMLOE); no se ha usado IA para él.';

/** Unresolved kinds, in the order the note lists them, and their labels (Spanish, translated by the caller). */
const KINDS = [
  ['course', 'Curso'],
  ['subject', 'Materia'],
  ['knowledge', 'Saberes básicos'],
  ['criterion', 'Criterios de evaluación'],
];

/**
 * @param {{source?: string, unresolved?: Array<{kind?: string, value?: unknown}>}|null|undefined} declared
 * @param {(text: string) => string} translate
 * @returns {{text: string, unresolved: Array<{kindLabel: string, values: string[]}>}|null}
 */
export function declaredNote(declared, translate = (text) => text) {
  if (!declared || declared.source !== 'package') {
    return null;
  }
  const byKind = new Map(KINDS.map(([kind]) => [kind, []]));
  (declared.unresolved || []).forEach((entry) => {
    if (entry && byKind.has(entry.kind) && typeof entry.value === 'string' && entry.value !== '') {
      byKind.get(entry.kind).push(entry.value);
    }
  });
  const unresolved = KINDS
    .filter(([kind]) => byKind.get(kind).length > 0)
    .map(([kind, label]) => ({ kindLabel: translate(label), values: byKind.get(kind) }));
  return { text: translate(DECLARED_TEXT), unresolved };
}
