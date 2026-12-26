import { TERMS, buildPayload, validate } from './governanceModel.js';
import { COURSE, SUBJECT, RELATION } from './alignmentTree.js';
import { MAX_AXES } from './axisLimit.js';

/**
 * Pure model of the batch licence and authorship form (TASK-028 slice 4).
 * The server re-validates everything (BatchRequest, BatchSelection); this
 * only lets the form warn early and decide what to show. No DOM.
 */

export const BATCH_KEYS = ['licence', 'creator', 'publisher', 'rightsHolder', 'resourceType', 'theme', 'course'];

/** Written by the re-cataloguer (TASK-108, ADR-0048), so never in a batch with the others. */
const CURRICULAR_KEYS = ['theme', 'course'];

const KEY_TERM = {
    licence: TERMS.LICENCE,
    creator: TERMS.CREATOR,
    publisher: TERMS.PUBLISHER,
    rightsHolder: TERMS.RIGHTS_HOLDER,
    resourceType: TERMS.RESOURCE_TYPE,
    theme: RELATION,
    course: COURSE
};

const TOGGLE_TEXT = {
    licence: 'Asignar licencia',
    creator: 'Asignar autoría',
    publisher: 'Asignar editor',
    rightsHolder: 'Asignar titular de derechos',
    resourceType: 'Asignar tipo de recurso',
    theme: 'Asignar temática',
    course: 'Asignar curso y materia'
};

/**
 * One toggle per batch field, in form order. Each names its field (the field
 * itself stays hidden until ticked) and carries its own degradation notice,
 * so the notice shows next to the field it explains.
 */
export function fieldToggles(notices) {
    return BATCH_KEYS.map((key) => ({
        key,
        term: KEY_TERM[key],
        text: TOGGLE_TEXT[key],
        notice: (notices && notices[KEY_TERM[key]]) ? String(notices[KEY_TERM[key]]) : null
    }));
}

/** `theme` is a list of ids; `course` is {course, subject}, with the subject optional. */
function batchPayload(ticked) {
    const payload = buildPayload(ticked);
    if (ticked.theme) {
        payload[RELATION] = ticked.theme.map(String);
    }
    if (ticked.course) {
        payload[COURSE] = ticked.course.course ? [String(ticked.course.course)] : [];
        if (ticked.course.subject) {
            payload[SUBJECT] = [String(ticked.course.subject)];
        }
    }
    return payload;
}

/** Mirrors BatchRequest: no-field, required, then GovernanceFields' own rules. */
export function validateBatch(ticked) {
    const keys = BATCH_KEYS.filter((key) => Object.prototype.hasOwnProperty.call(ticked, key));
    if (!keys.length) {
        return { _: 'no-field' };
    }
    const curricular = keys.filter((key) => CURRICULAR_KEYS.includes(key));
    if (curricular.length && curricular.length < keys.length) {
        return { _: 'mixed' };
    }
    const payload = batchPayload(ticked);
    const errors = {};
    keys.forEach((key) => {
        if (!payload[KEY_TERM[key]].length) {
            errors[KEY_TERM[key]] = 'required';
        }
    });
    if ((payload[RELATION] || []).length > MAX_AXES) {
        errors[RELATION] = 'too-many-themes';
    }
    return Object.assign(validate(ticked), errors);
}

export function previewPairs({ ticked, mode, csrf, selection }) {
    const payload = batchPayload(ticked);
    const pairs = [];
    [...BATCH_KEYS.map((key) => KEY_TERM[key]), SUBJECT].forEach((term) => {
        const list = [TERMS.CREATOR, RELATION, COURSE, SUBJECT].includes(term) ? '[]' : '';
        (payload[term] || []).forEach((value) => pairs.push([`governance[${term}]${list}`, value]));
    });
    pairs.push(['mode', mode], ['csrf', csrf]);
    if ('matching' === selection.scope) {
        pairs.push(['scope', 'matching'], ['query', selection.query]);
    } else {
        selection.ids.forEach((id) => pairs.push(['ids[]', String(id)]));
    }
    return pairs;
}

export function selectionAfterToggle(state, event) {
    if ('clear' === event.type) {
        return { ...state, scope: 'ids', checked: 0 };
    }
    if ('select-matching' === event.type) {
        return { ...state, scope: 'matching' };
    }
    const checked = event.checked;
    const scope = 'matching' === state.scope && checked === state.pageCount ? 'matching' : 'ids';
    return { ...state, checked, scope };
}

export function stripModel(state) {
    if ('matching' === state.scope) {
        return { visible: true, text: 'matching-all', action: 'clear', count: state.totalMatching };
    }
    const pageFull = state.pageCount > 0 && state.checked === state.pageCount;
    if (pageFull && state.totalMatching > state.pageCount) {
        return { visible: true, text: 'page-all', action: 'select-matching', count: state.totalMatching };
    }
    return { visible: false, text: '', action: null, count: 0 };
}

export function previewModel(response) {
    const replace = 'replace' === response.mode;
    const rows = Object.entries(response.summary || {}).map(([term, field]) => ({
        term,
        write: field.write,
        other: replace ? field.overwrite : field.skipped_has_value,
        otherKind: replace ? 'overwrite' : 'skipped',
        ...(field.locked ? { locked: field.locked } : {})
    }));
    const overwriteTotal = replace ? rows.reduce((sum, row) => sum + row.other, 0) : 0;
    return {
        rows,
        canApply: response.writeTotal > 0,
        needsOverwriteConfirm: overwriteTotal > 0,
        overwriteTotal,
        writeTotal: response.writeTotal
    };
}

export function resultModel(state) {
    if ('in_progress' === state.status) {
        const percent = state.total > 0 ? Math.floor((state.done / state.total) * 100) : 0;
        return { finished: false, percent, status: 'in_progress' };
    }
    const tallies = state.tallies || {};
    return {
        finished: true,
        percent: 100,
        status: state.status,
        code: state.code,
        batch: state.batch,
        tallies,
        failed: tallies.failed || []
    };
}

export const UNDO_KIND = 'governance-batch-undo';

const JOB_KINDS = ['batch', 'undo'];

/** What localStorage keeps for the tracked Job (slice 5a: the kind too). */
export function rememberedJob(jobId, kind) {
    return JSON.stringify({ jobId, kind });
}

/**
 * The tracked Job, or null. A slice 4 tab stored the bare id: it is a batch.
 */
export function storedJob(raw) {
    if (null === raw || undefined === raw || '' === raw) {
        return null;
    }
    let parsed;
    try {
        parsed = JSON.parse(raw);
    } catch (error) {
        return null;
    }
    if ('number' === typeof parsed) {
        return Number.isInteger(parsed) && parsed > 0 ? { jobId: parsed, kind: 'batch' } : null;
    }
    if (parsed && Number.isInteger(parsed.jobId) && parsed.jobId > 0 && JOB_KINDS.includes(parsed.kind)) {
        return { jobId: parsed.jobId, kind: parsed.kind };
    }
    return null;
}

const UNDO_ACTION = { none: 'undo', partial: 'retry' };
const UNDO_BADGE = { running: 'running', done: 'done', partial: 'partial' };

/** One row of «Lotes recientes»: labels for its fields, and which action or badge it shows. */
export function recentRowModel(batch, labels) {
    const state = (batch.undo && batch.undo.state) || 'none';
    return {
        jobId: batch.jobId,
        title: batch.batch,
        owner: batch.owner || null,
        terms: (batch.terms || []).map((term) => labels[term] || term),
        mode: ['fill', 'replace'].includes(batch.mode) ? batch.mode : '',
        planned: batch.planned,
        status: batch.status,
        action: UNDO_ACTION[state] || null,
        badge: UNDO_BADGE[state] || null
    };
}

/** Progress and outcome of a batch undo. */
export function undoResultModel(state) {
    if ('in_progress' === state.status) {
        const percent = state.total > 0 ? Math.floor((state.done / state.total) * 100) : 0;
        return { finished: false, percent, status: 'in_progress' };
    }
    const tallies = state.tallies || {};
    return {
        finished: true,
        status: state.status,
        code: state.code || tallies.code,
        batch: state.batch,
        figures: {
            undone: tallies.undone || 0,
            modifiedLater: tallies.modified_later || 0,
            notInBatch: tallies.not_in_batch || 0,
            alreadyUndone: tallies.already_undone || 0,
            failed: (tallies.failed || []).length
        },
        review: tallies.review || []
    };
}
