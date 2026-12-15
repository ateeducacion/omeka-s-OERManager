/**
 * The curricular selector's rows (TASK-090 part 2b, spec «Edit mode: the
 * selector»), after eXeLearning's LOMLOE iDevice: Etapa and Curso bars, a
 * column of subjects, and the «Seleccionados» panel. Pure: no DOM, no jQuery.
 *
 * `lists` is the panel's cache of `search-terms?browse=1` answers, keyed by
 * browseKey(dimension, parentId): {status, results}. The stage is navigation
 * only (ADR-0022): nothing here writes a value.
 */
import { COURSE, SUBJECT, TEACHES, LEAF_TERMS, subjectName } from './alignmentTree.js';
import { STAGE, browseKey } from './curriculumBrowse.js';
import { normalizeFilterText } from './leafTreeModel.js';

const ID = /^[1-9]\d*$/;

const id = (value) => String(value == null ? '' : value);

export function listResults(lists, dimension, parentId) {
    const entry = lists && lists[browseKey(dimension, parentId == null ? '' : parentId)];
    return ((entry && entry.results) || []).filter((result) => result && ID.test(id(result.id)));
}

/** The stage whose course list holds this course, or null while unknown. */
export function stageOfCourse(lists, courseId) {
    const target = id(courseId);
    const stage = listResults(lists, STAGE, '').find((one) => listResults(lists, COURSE, id(one.id))
        .some((course) => id(course.id) === target));
    return stage ? id(stage.id) : null;
}

/** Stages where the REA has a course (Review Focus 1). */
export function markedStages(lists, state) {
    const marked = new Set();
    state.values[COURSE].forEach((course) => {
        const stage = stageOfCourse(lists, course.id);
        if (stage) {
            marked.add(stage);
        }
    });
    return marked;
}

/** Where the selector opens: the REA's first course whose stage is known. */
export function startPoint(state, lists) {
    for (const course of state.values[COURSE]) {
        const stage = stageOfCourse(lists, course.id);
        if (stage) {
            return { stage, course: id(course.id) };
        }
    }
    return { stage: null, course: null };
}

export function barRows(results, currentId, marked) {
    return (results || []).map((result) => ({
        id: id(result.id),
        name: String(result.title || ''),
        on: id(result.id) === id(currentId),
        marked: !!(marked && marked.has(id(result.id))),
        result
    }));
}

function leavesOf(state, subjectId) {
    return LEAF_TERMS.flatMap((term) => state.values[term].filter((leaf) => state.subjectOf[leaf.id] === subjectId));
}

/** The focused course's subjects; the filter ignores case and accents (Review Focus 3). */
export function subjectRows(results, state, currentId, filter) {
    const query = normalizeFilterText(filter || '');
    const chosen = new Map(state.values[SUBJECT].map((subject) => [subject.id, subject]));
    return (results || [])
        .map((result) => {
            const subjectId = id(result.id);
            const leaves = leavesOf(state, subjectId);
            const value = chosen.get(subjectId);
            return {
                id: subjectId,
                name: subjectName(result.title, result.parentTitle),
                title: String(result.title || ''),
                on: subjectId === id(currentId),
                count: leaves.length,
                ai: leaves.some((leaf) => leaf.ai) || !!(value && value.ai),
                chosen: !!value,
                result
            };
        })
        .filter((row) => !query || normalizeFilterText(row.name).includes(query));
}

/** «Seleccionados»: placement's courses, each subject with its leaves (C first). */
export function selectedGroups(layout) {
    return layout.courses.map((course) => ({
        id: course.id,
        title: course.title,
        subjects: course.subjects.map((subject) => {
            const leaves = [...LEAF_TERMS].reverse().flatMap((term) => subject[term].map((leaf) => ({
                term, kind: TEACHES === term ? 'S' : 'C', id: leaf.id, title: leaf.title, ai: leaf.ai
            })));
            return { id: subject.id, name: subject.name, only: !leaves.length, ai: subject.ai, leaves };
        })
    }));
}

/** Leaves plus subjects chosen on their own: what the panel's counter shows. */
export function selectedCount(state) {
    const leaves = LEAF_TERMS.reduce((sum, term) => sum + state.values[term].length, 0);
    const alone = state.values[SUBJECT].filter((subject) => !leavesOf(state, subject.id).length).length;
    return leaves + alone;
}

/**
 * Why a bar or the subject column is empty (final review of 2b, I3): still
 * loading, failed, nothing there, or nothing matching the filter. '' when it
 * has rows. Untranslated: the UI passes it through jsTranslate.
 */
export function listMessage(entry, shown, filter) {
    if (shown > 0) {
        return '';
    }
    if (!entry || 'loading' === entry.status) {
        return 'Cargando…';
    }
    if ('error' === entry.status) {
        return 'No se pudo cargar.';
    }
    if (filter && (entry.results || []).length) {
        return 'Ninguna coincide con el filtro.';
    }
    return 'Sin elementos.';
}
