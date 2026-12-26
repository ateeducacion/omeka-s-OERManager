import {
    COURSE, SUBJECT, TEACHES, ASSESSES, LEAF_TERMS, RELATION, TERM_LABELS,
    createState, learnTrees, placement, treeBatches,
    addCourse, removeValue, removeCourse, checkLeaf, uncheckLeaf, addSubjectOnly, dropSubject,
    alignmentPairs, mergeProposal, changeCounts, aiCount, setDelta, diffCounts, subjectName
} from '../core/alignmentTree.js';
import { treeViews, filterTrees, filterStatus, retiredById, selectableIds, twistyNote } from '../core/leafTreeModel.js';
import { STAGE, browseKey, browseRequest } from '../core/curriculumBrowse.js';
import {
    listResults, listMessage, stageOfCourse, markedStages, startPoint, barRows, subjectRows, selectedGroups, selectedCount
} from '../core/selectorModel.js';
import { valuesFor } from '../core/anchorData.js';
import { normalizeSuggestions, suggestionRows } from '../core/aiSuggestions.js';
import { pendingAxes, subjectsKey } from '../core/axisSuggestions.js';
import { addChip, buildDimensionSelector, chipIdsByTerm, disableApply, CHIPS_CHANGED } from './termPicker.js';

/**
 * The curricular alignment editor (TASK-065 part B, spec B8; look: ADR-0024).
 *
 * Master-detail: a navigator (courses → subjects with their counts, «Sin
 * encajar», the thematic axis) selects the ONE subject the detail shows, with
 * tabs for knowledge and criteria. A footer counts the pending changes and
 * «Revisar cambios» opens the review step in the same panel, where the
 * grouped diff (rendered by recatalog.js) and «Confirmar re-catalogación»
 * live. Every decision about values is the model's (core/alignmentTree.js).
 *
 * Re-renders keep what the curator opened, closed and typed; a checkbox only
 * refreshes counts, so a long list keeps its scroll.
 */

const STATE = 'oerAlignment';
const UI = 'oerAlignmentUi';

function t(text) {
    return Omeka.jsTranslate(text);
}

function domId($panel, parts) {
    return ['oer-align', $panel.data('item-id')].concat(parts).join('-').replace(/[^\w-]/g, '');
}

export function editorState($panel) {
    return $panel.data(STATE) || null;
}

function setState($panel, state) {
    $panel.data(STATE, state);
    // A change of selection invalidates the last preview. If it happens while
    // the review step is open (an AI proposal finishing, say), the curator is
    // taken back to editing and told why (final review B8, I2).
    disableApply($panel);
    const $review = $panel.find('.oer-ae-review');
    if ($review.length && !$review.prop('hidden')) {
        showEdit($panel);
        $panel.find('.oer-recatalog-diff').text(t('La selección cambió: revisa los cambios de nuevo.'));
    }
}

function ui($panel) {
    return $panel.data(UI);
}

function announce($panel, text) {
    $panel.find('.oer-align-status').text(text);
}

export function editorPairs($panel) {
    const state = editorState($panel);
    return state ? alignmentPairs(state) : [];
}

/** Loads the trees of these subjects (in batches of 10) and re-renders. */
function loadTrees($panel, subjectIds) {
    const view = ui($panel);
    const ids = subjectIds.filter((id) => !(id in view.trees));
    if (!ids.length) {
        renderEditor($panel);
        return;
    }
    ids.forEach((id) => {
        view.trees[id] = undefined;
    });
    const linked = LEAF_TERMS
        .reduce((all, term) => all.concat(editorState($panel).values[term].map((one) => one.id)), [])
        .slice(0, 500);
    treeBatches(ids).forEach((batch) => {
        $.getJSON(view.config.curriculumTreeUrl, { about: batch, linked }).done((response) => {
            (response.trees || []).forEach((tree) => {
                view.trees[String(tree.subject.id)] = tree;
            });
            (response.invalid || []).forEach((id) => {
                view.trees[String(id)] = null;
            });
            retiredById(response).forEach((value, id) => view.retired.set(id, value));
            // Learning where values hang is not a change of selection.
            $panel.data(STATE, learnTrees(editorState($panel), response));
            renderEditor($panel);
        }).fail(() => {
            batch.forEach((id) => {
                view.trees[id] = null;
                view.errors[id] = true;
            });
            $panel.data(STATE, learnTrees(editorState($panel), { trees: [], invalid: batch }));
            renderEditor($panel);
        });
    });
}

/** One browse list (stages, a stage's courses, a course's subjects), cached per panel. */
function fetchList($panel, dimension, parentId, then) {
    const view = ui($panel);
    const listKey = browseKey(dimension, parentId == null ? '' : parentId);
    const entry = view.lists[listKey];
    if (entry && 'error' !== entry.status) {
        if (then && 'loaded' === entry.status) {
            then();
        }
        return;
    }
    const request = browseRequest(dimension, parentId);
    if (!request) {
        return;
    }
    view.lists[listKey] = { status: 'loading', results: [] };
    $.getJSON(view.config.searchTermsUrl, request).done((response) => {
        view.lists[listKey] = { status: 'loaded', results: (response && response.results) || [] };
        if (then) {
            then();
        }
        renderEditor($panel);
    }).fail(() => {
        view.lists[listKey] = { status: 'error', results: [] };
        renderEditor($panel);
    });
}

/** Stages, then every stage's courses: enough to place the REA's courses. */
function loadStages($panel) {
    fetchList($panel, STAGE, '', () => {
        // Each course list that arrives may place the REA's first course; a
        // failed stage does not hold the others back (final review of 2b, I4).
        listResults(ui($panel).lists, STAGE, '').forEach((stage) => fetchList($panel, COURSE, String(stage.id), () => ensureStart($panel)));
    });
}

/** Opens on the REA's first course (spec), once; later the curator steers. */
function ensureStart($panel) {
    const view = ui($panel);
    if (view.started || view.course) {
        return;
    }
    const start = startPoint(editorState($panel), view.lists);
    if (!start.course) {
        return;
    }
    view.started = true;
    goTo($panel, start.stage, start.course, null);
}

/** Navigates the selector; loads what that place needs. Writes nothing. */
function goTo($panel, stage, course, subject) {
    const view = ui($panel);
    view.stage = stage ? String(stage) : null;
    view.course = course ? String(course) : null;
    view.subject = subject ? String(subject) : null;
    if (view.stage) {
        fetchList($panel, COURSE, view.stage);
    }
    if (view.course) {
        fetchList($panel, SUBJECT, view.course, () => {
            if (!view.subject) {
                const first = listResults(view.lists, SUBJECT, view.course)[0];
                const chosen = editorState($panel).values[SUBJECT]
                    .find((one) => listResults(view.lists, SUBJECT, view.course).some((r) => String(r.id) === one.id));
                const pick = chosen ? chosen.id : (first ? String(first.id) : null);
                if (pick) {
                    view.subject = pick;
                    loadTrees($panel, [pick]);
                }
            }
        });
    }
    if (view.subject) {
        loadTrees($panel, [view.subject]);
    }
    renderEditor($panel);
}

function pill($panel, dimension, row) {
    return button('oer-ae-pill', row.name, {
        id: domId($panel, ['pill', dimension, row.id]),
        'data-dimension': dimension, 'data-id': row.id, 'aria-pressed': row.on ? 'true' : 'false'
    }).toggleClass('is-marked', row.marked)
        .append(row.marked ? $('<span>').addClass('oer-ae-dot').attr('aria-hidden', 'true') : null)
        .append(row.marked ? $('<span>').addClass('oer-visually-hidden').text(' (' + t('con selección') + ')') : null);
}

function renderBars($panel) {
    const view = ui($panel);
    const state = editorState($panel);
    const courseIds = new Set(state.values[COURSE].map((one) => one.id));
    const stages = barRows(listResults(view.lists, STAGE, ''), view.stage, markedStages(view.lists, state));
    const stageMessage = listMessage(view.lists[browseKey(STAGE, '')], stages.length, '');
    $panel.find(`.oer-ae-bar[data-dimension="${STAGE}"] .oer-ae-pills`).empty()
        .append(stageMessage ? $('<span>').addClass('oer-ae-muted').text(t(stageMessage)) : null)
        .append(stages.map((row) => pill($panel, STAGE, { ...row, name: row.name.replace(/^Educación /, '') })));
    const courses = view.stage ? barRows(listResults(view.lists, COURSE, view.stage), view.course, courseIds) : [];
    $panel.find(`.oer-ae-bar[data-dimension="${COURSE}"] .oer-ae-pills`).empty()
        .append(courses.length ? courses.map((row) => pill($panel, COURSE, row))
            : $('<span>').addClass('oer-ae-muted').text(view.stage
                ? t(listMessage(view.lists[browseKey(COURSE, view.stage)], 0, '') || 'Cargando…')
                : t('Elige una etapa.')));
}

function renderSubjects($panel) {
    const view = ui($panel);
    const rows = view.course
        ? subjectRows(listResults(view.lists, SUBJECT, view.course), editorState($panel), view.subject, view.subjectFilter)
        : [];
    const $list = $panel.find('.oer-ae-subj-list').empty();
    rows.forEach((row) => {
        const $button = button('oer-ae-subj', '', {
            id: domId($panel, ['subj', row.id]), 'data-id': row.id, 'aria-current': row.on ? 'true' : 'false'
        }).toggleClass('is-chosen', row.chosen)
            .append($('<span>').addClass('oer-ae-subj-name').text(row.name));
        const $meta = $('<span>').addClass('oer-ae-subj-meta');
        if (row.ai) {
            $meta.append($('<span>').addClass('oer-ae-ai-mark').text(t('IA')));
        }
        if (row.count) {
            $meta.append($('<span>').addClass('oer-ae-count').text(String(row.count)));
        }
        $list.append($('<li>').append($button.append($meta)));
    });
    if (!rows.length) {
        $list.append($('<li>').addClass('oer-ae-muted').text(view.course
            ? t(listMessage(view.lists[browseKey(SUBJECT, view.course)], 0, view.subjectFilter) || 'Cargando…')
            : t('Elige un curso.')));
    }
}

function renderSelected($panel, layout) {
    const view = ui($panel);
    const state = editorState($panel);
    $panel.find('.oer-ae-selected-count').text(String(selectedCount(state)));
    const $slot = $panel.find('.oer-ae-unfitted-slot').empty();
    const $unfitted = renderUnfitted($panel, layout.unfitted);
    if ($unfitted) {
        $slot.append($unfitted);
    }
    if (layout.pending) {
        $slot.append($('<p>').addClass('oer-ae-muted').text(t('Cargando…')));
    }
    const $list = $panel.find('.oer-ae-selected-list').empty();
    selectedGroups(layout).forEach((course) => {
        const $course = $('<section>').addClass('oer-ae-sel-course')
            .append($('<h6>').addClass('oer-ae-label').text(course.title));
        course.subjects.forEach((subject) => {
            $course.append(button('oer-ae-sel-subject', subject.name, {
                id: domId($panel, ['sel', subject.id]), 'data-course': course.id, 'data-id': subject.id
            }));
            const $leaves = $('<ul>').addClass('oer-ae-sel-leaves');
            subject.leaves.forEach((one) => {
                $leaves.append($('<li>').addClass('oer-ae-sel-leaf')
                    .append($('<span>').addClass('oer-ae-code').attr('aria-hidden', 'true').text(one.kind))
                    .append(button('oer-ae-sel-go', one.title, {
                        id: domId($panel, ['sel', subject.id, one.id]),
                        'data-course': course.id, 'data-subject': subject.id, 'data-term': one.term
                    }))
                    .append(one.ai ? $('<span>').addClass('oer-ae-ai-mark').text(t('IA')) : null)
                    .append(button('oer-ae-x oer-align-remove', '✕', {
                        'data-kind': one.term, 'data-id': one.id, 'data-name': one.title,
                        'aria-label': t('Quitar') + ' ' + one.title
                    })));
            });
            if (subject.only) {
                $leaves.append($('<li>').addClass('oer-ae-muted').text(t('Solo la materia, sin saberes ni criterios')));
            }
            $course.append($leaves);
        });
        $list.append($course);
    });
    if (!layout.courses.length && !$unfitted) {
        $list.append($('<p>').addClass('oer-ae-muted')
            .text(t('Aún no hay nada seleccionado. Marca saberes o criterios: su curso y su materia se añaden solos.')));
    }
    if (!view.course && !layout.courses.length) {
        $panel.find('.oer-ae-detail').attr('data-empty', 'true');
    }
}

function button(classes, text, attrs = {}) {
    return $('<button>').attr(Object.assign({ type: 'button' }, attrs)).addClass(classes).text(text);
}

export function buildAlignmentEditor(config, $panel, recatalog) {
    $panel.data(STATE, createState(recatalog.current));
    $panel.data(UI, {
        config, subject: null, tab: ASSESSES, trees: {}, errors: {},
        retired: new Map(), filters: {}, focus: null,
        // TASK-090 part 2b: the selector's navigation (never written, ADR-0022).
        stage: null, course: null, lists: {}, subjectFilter: '', started: false,
        axisInitial: valuesFor(recatalog, RELATION).map((one) => String(one.id)),
        axisSuggestions: {}
    });

    const $editor = $('<div>').addClass('oer-align-editor');

    // Header: the AI entry point and how much it has proposed.
    const $header = $('<div>').addClass('oer-ae-header')
        .append($('<h4>').addClass('oer-ae-title').text(t('Anclaje curricular')))
        .append($('<p>').addClass('oer-ae-ai-count').prop('hidden', true));
    if (config.aiEnabled) {
        $header.append(button('button oer-recatalog-ai oer-ae-ai', t('Proponer con IA')))
            .append(button('button oer-recatalog-ai-cancel oer-ae-quiet', t('Detener la propuesta')));
    }
    $editor.append($header);

    // Edit view (TASK-090 part 2b): Etapa and Curso bars, then subjects,
    // the focused subject's criteria and knowledge, and «Seleccionados».
    const $selected = $('<aside>').addClass('oer-ae-selected').attr('aria-label', t('Seleccionados'))
        .append($('<div>').addClass('oer-ae-selected-head')
            .append($('<h5>').addClass('oer-ae-label').text(t('Seleccionados')))
            .append($('<span>').addClass('oer-ae-selected-count').attr({ role: 'status', 'aria-live': 'polite' })))
        .append($('<div>').addClass('oer-ae-unfitted-slot'))
        .append($('<div>').addClass('oer-ae-selected-list'))
        .append($('<section>').addClass('oer-ae-axis')
            .append($('<h5>').addClass('oer-ae-label').text(t(TERM_LABELS[RELATION])))
            .append($('<div>').addClass('oer-recatalog-dims')
                .append(buildDimensionSelector(RELATION, t(TERM_LABELS[RELATION]), valuesFor(recatalog, RELATION), false)))
            .append($('<div>').addClass('oer-ae-axis-suggest').prop('hidden', true)));
    const filterId = domId($panel, ['subject', 'filter']);
    $editor.append($('<div>').addClass('oer-ae-body oer-ae-selector')
        .append($('<div>').addClass('oer-ae-bars')
            .append($('<div>').addClass('oer-ae-bar').attr({ 'data-dimension': STAGE, role: 'group', 'aria-label': t('Etapa') })
                .append($('<span>').addClass('oer-ae-label').text(t('Etapa')), $('<div>').addClass('oer-ae-pills')))
            .append($('<div>').addClass('oer-ae-bar').attr({ 'data-dimension': COURSE, role: 'group', 'aria-label': t('Curso') })
                .append($('<span>').addClass('oer-ae-label').text(t('Curso')), $('<div>').addClass('oer-ae-pills'))))
        .append($('<div>').addClass('oer-ae-columns')
            .append($('<nav>').addClass('oer-ae-subjects-col').attr('aria-label', t('Materias'))
                .append($('<label>').addClass('oer-ae-label').attr('for', filterId).text(t('Materias')))
                .append($('<input>').attr({ type: 'search', id: filterId, autocomplete: 'off', placeholder: t('Filtrar…') })
                    .addClass('oer-ae-subject-filter'))
                .append($('<ul>').addClass('oer-ae-subj-list')))
            .append($('<section>').addClass('oer-ae-detail'))
            .append($selected)));

    // Footer: pending changes and the way to the review step.
    $editor.append($('<div>').addClass('oer-ae-footer oer-recatalog-footer')
        .append($('<p>').addClass('oer-ae-changes'))
        .append($('<p>').addClass('oer-recatalog-diff oer-ae-footer-status').attr({ role: 'status', 'aria-live': 'polite' }))
        .append($('<div>').addClass('oer-ae-footer-actions')
            .append(button('button oer-recatalog-cancel oer-ae-quiet', t('Cancelar')))
            .append(button('button oer-recatalog-preview oer-ae-primary', t('Revisar cambios')))));

    // Review step (spec B8): the grouped diff and the only «Confirmar».
    const reviewHeadingId = domId($panel, ['review', 'heading']);
    $editor.append($('<section>').addClass('oer-ae-review').attr('aria-labelledby', reviewHeadingId).prop('hidden', true)
        .append($('<div>').addClass('oer-ae-review-head')
            .append(button('button oer-ae-back oer-ae-quiet', t('Seguir editando')))
            .append($('<div>')
                .append($('<h4>').attr({ id: reviewHeadingId, tabindex: '-1' }).addClass('oer-ae-title').text(t('Revisar los cambios')))
                .append($('<p>').addClass('oer-ae-muted').text(t('Nada se escribe en el recurso educativo hasta que confirmes.')))))
        .append($('<div>').addClass('oer-ae-review-grid')
            .append($('<div>').addClass('oer-ae-review-body'))
            .append($('<aside>').addClass('oer-ae-review-aside')
                .append($('<h5>').addClass('oer-ae-label').text(t('Resumen')))
                .append($('<dl>').addClass('oer-ae-summary'))
                .append($('<p>').addClass('oer-ae-note').text(t('Se guarda quién y cuándo, y podrás deshacerlo desde el historial.')))
                .append(button('button oer-recatalog-apply oer-ae-primary', t('Confirmar re-catalogación'), { disabled: 'disabled' }))
                .append(button('button oer-ae-back oer-ae-quiet', t('Seguir editando'))))));

    $editor.append($('<p>').addClass('oer-align-status oer-visually-hidden').attr({ role: 'status', 'aria-live': 'polite' }));
    return $editor;
}

export function openAlignmentEditor(config, $panel) {
    const state = editorState($panel);
    if (!state) {
        return;
    }
    renderEditor($panel);
    loadTrees($panel, state.values[SUBJECT].map((subject) => subject.id));
    loadStages($panel);
}

export function proposeIntoEditor(config, $panel, alignment, justifications, suggestions) {
    const state = editorState($panel);
    if (!state) {
        return 0;
    }
    // TASK-068 option 2: drawn above each subject's tree by renderLeaves.
    ui($panel).suggestions = normalizeSuggestions(suggestions);
    const { state: next, added } = mergeProposal(state, alignment, justifications);
    setState($panel, next);
    loadTrees($panel, next.values[SUBJECT].map((subject) => subject.id));
    ensureStart($panel);
    return added;
}

/**
 * Switches to the review step, fills its summary from the server's diff (the
 * thematic axis included), focuses its heading.
 */
export function showReview($panel, diff) {
    const state = editorState($panel);
    const counts = diffCounts(diff);
    const $editor = $panel.find('.oer-align-editor');
    $editor.find('.oer-ae-summary').empty().append(
        $('<dt>').text(t('Se añaden')), $('<dd>').addClass('oer-ae-added').text('+' + counts.added),
        $('<dt>').text(t('Se quitan')), $('<dd>').addClass('oer-ae-removed').text('−' + counts.removed),
        $('<dt>').text(t('Propuestos por la IA')), $('<dd>').addClass('oer-ae-ai-text').text(String(aiCount(state)))
    );
    $editor.find('.oer-ae-body, .oer-ae-footer').prop('hidden', true);
    $editor.find('.oer-ae-review').prop('hidden', false);
    $editor.find('.oer-ae-review [tabindex="-1"]').first().trigger('focus');
}

/** Back to editing, everything kept; the focus returns to «Revisar cambios». */
export function showEdit($panel) {
    const $editor = $panel.find('.oer-align-editor');
    $editor.find('.oer-ae-review').prop('hidden', true);
    $editor.find('.oer-ae-body, .oer-ae-footer').prop('hidden', false);
    $editor.find('.oer-recatalog-preview').trigger('focus');
}

function aiMark(why, $panel, key) {
    const $mark = $('<span>').addClass('oer-ae-ai-mark').text(t('IA'));
    if (!why) {
        return $mark;
    }
    // The reason is there, collapsed, so it does not anchor the curator (PEND-013).
    return $('<details>').addClass('oer-ae-why').attr('id', domId($panel, ['why', key]))
        .append($('<summary>').append($mark, $('<span>').text(t('Ver porqué'))), $('<p>').text(why));
}








function renderUnfitted($panel, unfitted) {
    const state = editorState($panel);
    const view = ui($panel);
    const $items = $('<ul>').addClass('oer-ae-unfitted-list');
    const removeButton = (kind, id, name) => button('oer-ae-link oer-ae-danger-link oer-align-remove', t('Quitar'), {
        'data-kind': kind, 'data-id': id, 'data-name': name, 'aria-label': t('Quitar') + ' ' + name
    });
    unfitted.subjects.forEach((subject) => {
        const courseId = state.courseOf[subject.id];
        const $li = $('<li>').append($('<span>').addClass('oer-ae-unfitted-name')
            .text(t('Materia') + ': ' + subject.title));
        if (subject.ai) {
            $li.append(aiMark('', $panel, 'unfit-' + subject.id));
        }
        const $actions = $('<span>').addClass('oer-ae-unfitted-actions');
        if (courseId && state.courseTitles[courseId]) {
            $actions.append(button('button oer-ae-small oer-align-add-course',
                t('Añadir') + ' ' + state.courseTitles[courseId], { 'data-id': courseId, 'data-title': state.courseTitles[courseId] }));
        }
        $actions.append(removeButton('subject', subject.id, subject.title));
        $li.append($actions);
        // Its knowledge and criteria are listed too, never hidden (spec B3).
        const $leaves = $('<ul>').addClass('oer-ae-unfitted-leaves');
        LEAF_TERMS.forEach((term) => subject[term].forEach((leaf) => {
            $leaves.append($('<li>').append($('<span>').text(t(TERM_LABELS[term]) + ': ' + leaf.title), removeButton(term, leaf.id, leaf.title)));
        }));
        if ($leaves.children().length) {
            $li.append($leaves);
        }
        $items.append($li);
    });
    LEAF_TERMS.forEach((term) => unfitted[term].forEach((leaf) => {
        const retired = view.retired.get(leaf.id);
        const $li = $('<li>').append($('<span>').addClass('oer-ae-unfitted-name').text(t(TERM_LABELS[term]) + ': ' + leaf.title));
        if (retired) {
            $li.append($('<span>').addClass('oer-ae-muted').text(t('retirado')
                + (retired.replacedBy.length ? ' · ' + t('Sustituto:') + ' ' + retired.replacedBy.join(', ') : '')));
        }
        if (leaf.ai) {
            $li.append(aiMark(leaf.why, $panel, 'unfit-' + leaf.id));
        }
        $li.append($('<span>').addClass('oer-ae-unfitted-actions').append(removeButton(term, leaf.id, leaf.title)));
        $items.append($li);
    }));
    if (!$items.children().length) {
        return null;
    }
    const total = $items.children().length;
    return $('<section>').addClass('oer-ae-unfitted')
        .append($('<h5>').addClass('oer-ae-unfitted-title').text(t('Sin encajar') + ' · ' + total))
        .append($('<p>').addClass('oer-ae-unfitted-hint')
            .text(t('No cuelgan de un curso o una materia elegidos. Quítalos o añade lo que les falta.')))
        .append($items);
}

/** «1 elegido», «3 elegidos», '' for none. */
function chosenText(count) {
    return count ? count + ' ' + t(1 === count ? 'elegido' : 'elegidos') : '';
}

function buildNode($panel, term, subjectId, node, aiById) {
    const $li = $('<li>').addClass('oer-tree-node').attr('data-id', node.id);
    const childrenId = domId($panel, [term, subjectId, node.id, 'children']);
    const hasChildren = node.children.length > 0;
    if (!node.selectable) {
        $li.addClass('oer-tree-block-node oer-ae-block').append($('<button>').attr({
            type: 'button', 'aria-expanded': node.expanded ? 'true' : 'false', 'aria-controls': childrenId
        }).addClass('oer-tree-toggle oer-tree-block oer-ae-block-toggle')
            .append($('<span>').addClass('oer-ae-code').text(node.notation))
            .append($('<span>').addClass('oer-ae-block-title').text(node.definition || node.title.replace(/^\S+\s·\s/, '')))
            .append($('<span>').addClass('oer-tree-count oer-ae-block-count')
                .text(chosenText(node.selectedBelow))));
    } else {
        const checkId = domId($panel, [term, subjectId, node.id]);
        const ai = aiById.get(node.id);
        const $row = $('<div>').addClass('oer-ae-leaf').toggleClass('is-checked', node.checked).toggleClass('is-ai', !!(ai && node.checked));
        const note = twistyNote(node, term, t);
        if (hasChildren) {
            $row.append($('<button>').attr({
                type: 'button', 'aria-expanded': node.expanded ? 'true' : 'false', 'aria-controls': childrenId,
                'aria-label': t('Desplegar') + ' ' + (node.notation || node.title) + ' (' + note + ')'
            }).addClass('oer-tree-toggle oer-tree-twisty'));
        } else {
            // Keeps every checkbox in one column (spec B8 addendum, option B).
            $row.append($('<span>').addClass('oer-ae-twisty-gap').attr('aria-hidden', 'true'));
        }
        const $check = $('<input>').attr({ type: 'checkbox', id: checkId, value: node.id })
            .addClass('oer-tree-check')
            .attr({ 'data-title': node.title, 'data-term': term, 'data-subject': subjectId })
            .prop('checked', node.checked);
        const $label = $('<label>').attr('for', checkId)
            .append($('<span>').addClass('oer-ae-code').text(node.notation))
            .append($('<span>').addClass('oer-ae-leaf-text').text(node.definition || node.title));
        if (note) {
            $label.append($('<span>').addClass('oer-ae-twisty-note')
                .attr({ 'data-children': node.children.length, 'data-term': term }).text(note));
        }
        $row.append($check, $label);
        if (ai && node.checked) {
            $row.append(aiMark(ai.why, $panel, term + '-' + node.id));
        }
        $li.append($row);
    }
    if (hasChildren) {
        const $ul = $('<ul>').addClass('oer-tree-children').attr('id', childrenId).prop('hidden', !node.expanded);
        node.children.forEach((child) => $ul.append(buildNode($panel, term, subjectId, child, aiById)));
        $li.append($ul);
    }
    return $li;
}

function renderLeaves($panel, subject, term) {
    const state = editorState($panel);
    const view = ui($panel);
    const tree = view.trees[subject.id];
    const fkey = subject.id + '|' + term;
    const $box = $('<div>').addClass('oer-align-leaves').attr({ 'data-term': term, 'data-subject': subject.id });
    const response = { trees: [tree] };
    const [one] = treeViews(response, term, state.values[term].map((leaf) => leaf.id)).trees;
    if (!one || !one.nodes.length) {
        return $box.append($('<p>').addClass('oer-ae-muted').text(t('Sin términos vigentes en esta asignatura.')));
    }
    const inputId = domId($panel, [term, subject.id, 'filter']);
    const query = view.filters[fkey] || '';
    const result = filterTrees(response, term, query);
    $box.append($('<div>').addClass('oer-ae-filter')
        .append($('<label>').attr('for', inputId).text(t('Filtrar')))
        .append($('<input>').attr({ type: 'search', id: inputId, autocomplete: 'off', spellcheck: 'false', placeholder: t('Código o texto…') })
            .addClass('oer-align-filter').attr('data-fkey', fkey).val(query))
        .append($('<p>').addClass('oer-ae-muted oer-ae-filter-status').attr({ role: 'status', 'aria-live': 'polite' })
            .text(filterStatus(result, t))));
    const suggested = suggestionRows(one.nodes, (view.suggestions || {})[term] || []);
    if (suggested.length) {
        $box.append(renderSuggestions($panel, subject, term, suggested));
    }
    const aiById = new Map(state.values[term].filter((leaf) => leaf.ai).map((leaf) => [leaf.id, leaf]));
    const $list = $('<ul>').addClass('oer-tree-root oer-ae-blocks').attr('aria-label', t(TERM_LABELS[term]) + ' · ' + subject.name);
    one.nodes.forEach((node) => $list.append(buildNode($panel, term, subject.id, node, aiById)));
    if (result.active) {
        $list.find('.oer-tree-node').each(function () {
            this.hidden = !result.visible.has(String($(this).attr('data-id')));
        });
        $list.find('.oer-tree-toggle').each(function () {
            const open = result.expanded.has(String($(this).closest('.oer-tree-node').attr('data-id')));
            $(this).attr('aria-expanded', open ? 'true' : 'false');
            $list.find('#' + $(this).attr('aria-controls')).prop('hidden', !open);
        });
    }
    return $box.append($list);
}

/**
 * TASK-068 option 2: the AI's next most likely knowledge items or criteria of
 * this subject, closed by default, most likely first and without a number
 * (Jev's P(yes) is not calibrated). A check here is the same choice as in the
 * tree: both boxes stay in step.
 */
function renderSuggestions($panel, subject, term, rows) {
    const view = ui($panel);
    const fkey = subject.id + '|' + term;
    view.suggestionsOpen = view.suggestionsOpen || {};
    const $list = $('<ol>').addClass('oer-ae-suggestion-list');
    rows.forEach((row) => {
        const checkId = domId($panel, [term, subject.id, row.id, 'suggested']);
        $list.append($('<li>').addClass('oer-ae-suggestion')
            .append($('<input>').attr({ type: 'checkbox', id: checkId, value: row.id })
                .addClass('oer-ae-suggestion-check')
                .attr({ 'data-title': row.title, 'data-term': term, 'data-subject': subject.id })
                .prop('checked', row.checked))
            .append($('<label>').attr('for', checkId)
                .append($('<span>').addClass('oer-ae-code').text(row.notation))
                .append($('<span>').addClass('oer-ae-leaf-text').text(row.text))));
    });
    return $('<details>').addClass('oer-ae-suggestions').attr('data-fkey', fkey)
        .prop('open', !!view.suggestionsOpen[fkey])
        .append($('<summary>').text(t('Más sugerencias de la IA') + ' (' + rows.length + ')'))
        .append($('<p>').addClass('oer-ae-muted').text(t('De más a menos probable. Márcalas para añadirlas.')))
        .append($list);
}

/** The focused subject as the detail needs it, chosen or not (Review Focus 2). */
function detailSubject($panel, layout) {
    const view = ui($panel);
    if (!view.subject) {
        return null;
    }
    const placed = layout.courses.flatMap((course) => course.subjects).find((one) => one.id === view.subject);
    const tree = view.trees[view.subject];
    const result = listResults(view.lists, SUBJECT, view.course || '').find((one) => String(one.id) === view.subject);
    const title = (tree && tree.subject.title) || (result && result.title) || (placed && placed.title) || '';
    const courseTitle = (tree && tree.course && tree.course.title) || (result && result.parentTitle) || '';
    const state = editorState($panel);
    const view2 = { id: view.subject, title, courseTitle, name: subjectName(title, courseTitle), loaded: undefined !== tree };
    LEAF_TERMS.forEach((term) => {
        view2[term] = state.values[term].filter((leaf) => state.subjectOf[leaf.id] === view.subject);
    });
    view2.chosen = state.values[SUBJECT].some((one) => one.id === view.subject);
    return view2;
}

function tabLabel($panel, subject, term) {
    const tree = ui($panel).trees[subject.id];
    const total = tree ? selectableIds({ trees: [tree] }, term).size : 0;
    return t(TERM_LABELS[term]) + ' ' + subject[term].length + '/' + total;
}

function renderDetail($panel, layout) {
    const view = ui($panel);
    const $detail = $panel.find('.oer-ae-detail').empty().removeAttr('data-empty');
    const subject = detailSubject($panel, layout);
    if (!subject) {
        $detail.append($('<p>').addClass('oer-ae-empty').text(view.course
            ? t('← Elige una materia para ver sus criterios y saberes.')
            : t('Elige una etapa y un curso para empezar.')));
        return;
    }
    const $actions = $('<div>').addClass('oer-ae-detail-actions');
    if (subject.chosen) {
        // R2: wait for every tree, so the course is not dropped too early.
        $actions.append(button('button oer-ae-small oer-ae-danger-button oer-align-remove', t('Quitar materia'), {
            id: domId($panel, ['subject', subject.id, 'remove']), 'data-kind': 'subject', 'data-id': subject.id,
            'data-name': subject.name, 'aria-label': t('Quitar materia') + ' ' + subject.name
        }).prop('disabled', layout.pending > 0));
    } else {
        $actions.append(button('button oer-ae-small oer-align-add-only', t('Añadir solo la materia'), {
            id: domId($panel, ['subject', subject.id, 'add-only']), 'data-id': subject.id
        }));
    }
    $detail.append($('<div>').addClass('oer-ae-detail-head')
        .append($('<div>')
            .append($('<p>').addClass('oer-ae-muted oer-ae-detail-course').text(subject.courseTitle))
            .append($('<h4>').addClass('oer-ae-detail-title').text(subject.name)))
        .append($actions));
    const $tabs = $('<div>').addClass('oer-ae-tabs').attr({ role: 'tablist', 'aria-label': t('Términos de la materia') });
    const panelId = domId($panel, ['subject', subject.id, 'panel']);
    // Criteria first, as in the iDevice (spec).
    [ASSESSES, TEACHES].forEach((term) => {
        const on = term === view.tab;
        $tabs.append(button('oer-ae-tab', tabLabel($panel, subject, term), {
            role: 'tab', id: domId($panel, ['tab', term]), 'data-term': term,
            'aria-selected': on ? 'true' : 'false', 'aria-controls': panelId, tabindex: on ? '0' : '-1'
        }));
    });
    const $panelBody = $('<div>').addClass('oer-ae-tabpanel').attr({ role: 'tabpanel', id: panelId, 'aria-labelledby': domId($panel, ['tab', view.tab]) });
    if (undefined === view.trees[subject.id]) {
        $panelBody.append($('<p>').addClass('oer-ae-muted').text(t('Cargando…')));
    } else if (null === view.trees[subject.id]) {
        $panelBody.append($('<p>').addClass('oer-ae-muted').text(view.errors[subject.id]
            ? t('No se pudo cargar el árbol del currículo.')
            : t('La asignatura elegida no es una materia en curso del currículo.')));
    } else {
        $panelBody.append(renderLeaves($panel, subject, view.tab));
    }
    $detail.append($tabs, $panelBody);
}

/**
 * TASK-086 (ADR-0036): the axes the chosen subjects suggest, one button each.
 * The curator adds them or not; a failed request shows nothing, because the
 * search above still offers every axis.
 */
function renderAxisSuggestions($panel) {
    const view = ui($panel);
    const ids = editorState($panel).values[SUBJECT].map((one) => String(one.id));
    const key = subjectsKey(ids);
    if (key && !(key in view.axisSuggestions)) {
        view.axisSuggestions[key] = null;
        $.getJSON(view.config.searchTermsUrl, { dimension: RELATION, browse: 1, about: ids }).done((response) => {
            view.axisSuggestions[key] = (response && response.results) || [];
            renderAxisSuggestions($panel);
        });
    }
    const pending = pendingAxes(view.axisSuggestions[key], chipIdsByTerm($panel)[RELATION] || []);
    const $box = $panel.find('.oer-ae-axis-suggest').prop('hidden', 0 === pending.length).empty();
    if (pending.length) {
        $box.append($('<p>').text(t('Sugeridos por la materia:')));
        pending.forEach((axis) => $box.append(button('button oer-ae-small oer-ae-axis-add', '+ ' + axis.title, {
            'data-id': axis.id, 'data-title': axis.title, 'aria-label': t('Añadir temática') + ' ' + axis.title,
            title: axis.description || null
        })));
    }
}

function renderChrome($panel) {
    renderAxisSuggestions($panel);
    const state = editorState($panel);
    const curricular = changeCounts(state);
    const axis = setDelta(ui($panel).axisInitial, chipIdsByTerm($panel)[RELATION] || []);
    const added = curricular.added + axis.added;
    const removed = curricular.removed + axis.removed;
    const total = added + removed;
    const $changes = $panel.find('.oer-ae-changes').empty();
    $changes.append($('<strong>').text(total
        ? (1 === total ? t('1 cambio sin confirmar') : total + ' ' + t('cambios sin confirmar'))
        : t('Sin cambios')));
    $changes.append($('<span>').addClass('oer-ae-delta oer-ae-added').text('+' + added));
    $changes.append($('<span>').addClass('oer-ae-delta oer-ae-removed').text('−' + removed));
    const ai = aiCount(state);
    $panel.find('.oer-ae-ai-count').prop('hidden', 0 === ai).empty()
        .append($('<span>').addClass('oer-ae-ai-badge').text(String(ai)))
        .append(document.createTextNode(' ' + t('propuestas de la IA')));
}

function renderEditor($panel) {
    const $editor = $panel.find('.oer-align-editor');
    const view = ui($panel);
    const focus = view.focus || (document.activeElement && document.activeElement.id);
    view.focus = null;
    const opened = {};
    $editor.find('.oer-tree-toggle[aria-controls]').each(function () {
        opened[$(this).attr('aria-controls')] = 'true' === $(this).attr('aria-expanded');
    });
    const scroll = $editor.find('.oer-ae-tabpanel').scrollTop() || 0;
    const layout = placement(editorState($panel));
    // The focused subject is decided before anything is drawn: the navigator
    // marks it (aria-current) and the detail shows it.
    renderBars($panel);
    renderSubjects($panel);
    renderSelected($panel, layout);
    renderDetail($panel, layout);
    renderChrome($panel);
    $editor.find('.oer-tree-toggle[aria-controls]').each(function () {
        const target = $(this).attr('aria-controls');
        if (Object.prototype.hasOwnProperty.call(opened, target)) {
            toggle($(this), opened[target]);
        }
    });
    $editor.find('.oer-ae-tabpanel').scrollTop(scroll);
    if (focus) {
        const element = document.getElementById(focus);
        if (element) {
            element.focus();
        }
    }
}

/** A checkbox refreshes counts only: the list keeps its scroll and focus. */
function refreshCounts($panel) {
    const layout = placement(editorState($panel));
    const view = ui($panel);
    const focus = document.activeElement && document.activeElement.id;
    renderBars($panel);
    renderSubjects($panel);
    renderSelected($panel, layout);
    renderChrome($panel);
    const subject = detailSubject($panel, layout);
    if (subject) {
        LEAF_TERMS.forEach((term) => $panel.find(`.oer-ae-tab[data-term="${term}"]`).text(tabLabel($panel, subject, term)));
    }
    $panel.find('.oer-ae-detail .oer-tree-block-node').each(function () {
        const below = $(this).find('.oer-tree-children .oer-tree-check:checked').length;
        $(this).children('.oer-tree-block').find('.oer-tree-count').text(chosenText(below));
    });
    $panel.find('.oer-ae-detail .oer-tree-check').each(function () {
        $(this).closest('.oer-ae-leaf').toggleClass('is-checked', this.checked);
    });
    $panel.find('.oer-ae-detail .oer-ae-twisty-note').each(function () {
        const $note = $(this);
        const below = $note.closest('.oer-tree-node').children('.oer-tree-children').find('.oer-tree-check:checked').length;
        const children = Number($note.attr('data-children')) || 0;
        const text = twistyNote({ children: new Array(children).fill(null), selectedBelow: below }, $note.attr('data-term'), t);
        $note.text(text);
        $note.closest('.oer-ae-leaf').children('.oer-tree-twisty').attr('aria-label', t('Desplegar') + ' '
            + $note.siblings('.oer-ae-code').text() + ' (' + text + ')');
    });
    if (focus) {
        const element = document.getElementById(focus);
        if (element) {
            element.focus();
        }
    }
}

function toggle($button, open) {
    $button.attr('aria-expanded', open ? 'true' : 'false');
    $('#' + $button.attr('aria-controls')).prop('hidden', !open);
}

export function initAlignmentEditor(config) {
    if (!config.curriculumTreeUrl) {
        return;
    }
    const panelOf = (element) => $(element).closest('.oer-recatalog');

    $(document).on('click', '.oer-align-editor .oer-tree-toggle', function () {
        toggle($(this), 'true' !== $(this).attr('aria-expanded'));
    });

    // ArrowRight opens a branch, ArrowLeft closes it (as in today's trees).
    $(document).on('keydown', '.oer-align-editor .oer-tree-toggle', function (event) {
        if ('ArrowRight' !== event.key && 'ArrowLeft' !== event.key) {
            return;
        }
        event.preventDefault();
        if (('ArrowRight' === event.key) !== ('true' === $(this).attr('aria-expanded'))) {
            $(this).trigger('click');
        }
    });

    $(document).on('click', '.oer-align-editor .oer-ae-pill', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const dimension = $(this).attr('data-dimension');
        const id = String($(this).attr('data-id'));
        view.focus = this.id || null;
        if (STAGE === dimension) {
            goTo($panel, id, null, null);
        } else {
            goTo($panel, view.stage, id, null);
        }
    });

    $(document).on('click', '.oer-align-editor .oer-ae-subj', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        view.focus = this.id;
        goTo($panel, view.stage, view.course, String($(this).attr('data-id')));
    });

    $(document).on('input', '.oer-align-editor .oer-ae-subject-filter', function () {
        const $panel = panelOf(this);
        ui($panel).subjectFilter = String($(this).val() || '');
        renderSubjects($panel);
    });

    // «Seleccionados»: a subject or a leaf takes the selector to it.
    $(document).on('click', '.oer-align-editor .oer-ae-sel-subject, .oer-align-editor .oer-ae-sel-go', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const course = String($(this).attr('data-course'));
        const subject = String($(this).attr('data-subject') || $(this).attr('data-id'));
        const term = $(this).attr('data-term');
        if (term) {
            view.tab = term;
        }
        // Focus follows the jump: the subject, once the column shows it (I2).
        view.focus = domId($panel, ['subj', subject]);
        goTo($panel, stageOfCourse(view.lists, course), course, subject);
    });

    $(document).on('click', '.oer-align-editor .oer-align-add-only', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const subject = detailSubject($panel, placement(editorState($panel)));
        if (!subject) {
            return;
        }
        setState($panel, addSubjectOnly(editorState($panel), { id: subject.id, title: subject.title },
            { id: view.course, title: subject.courseTitle }));
        renderEditor($panel);
        announce($panel, t('Materia añadida:') + ' ' + subject.name);
    });

    $(document).on('click', '.oer-align-editor .oer-ae-tab', function () {
        const $panel = panelOf(this);
        ui($panel).tab = $(this).attr('data-term');
        ui($panel).focus = this.id;
        renderEditor($panel);
    });

    $(document).on('keydown', '.oer-align-editor .oer-ae-tab', function (event) {
        if ('ArrowRight' !== event.key && 'ArrowLeft' !== event.key) {
            return;
        }
        event.preventDefault();
        const $tabs = $(this).closest('[role="tablist"]').find('.oer-ae-tab');
        const next = $tabs.eq(($tabs.index(this) + ('ArrowRight' === event.key ? 1 : -1) + $tabs.length) % $tabs.length);
        next.trigger('click');
    });

    // A tree box and its «más sugerencias» twin are the same choice (TASK-068 option 2).
    $(document).on('change', '.oer-align-editor .oer-tree-check, .oer-align-editor .oer-ae-suggestion-check', function () {
        const $check = $(this);
        const $panel = panelOf(this);
        const tree = ui($panel).trees[String($check.attr('data-subject'))] || {};
        const leaf = {
            id: $check.val(), title: $check.attr('data-title'), subjectId: $check.attr('data-subject'),
            subjectTitle: (tree.subject && tree.subject.title) || '',
            courseId: tree.course ? String(tree.course.id) : '', courseTitle: (tree.course && tree.course.title) || ''
        };
        const term = $check.attr('data-term');
        setState($panel, this.checked ? checkLeaf(editorState($panel), term, leaf) : uncheckLeaf(editorState($panel), term, leaf.id));
        const twin = $check.hasClass('oer-tree-check') ? '.oer-ae-suggestion-check' : '.oer-tree-check';
        $panel.find(twin).filter((i, box) => box.value === this.value
            && $(box).attr('data-term') === $check.attr('data-term')).prop('checked', this.checked);
        refreshCounts($panel);
    });

    $(document).on('click', '.oer-align-editor .oer-ae-suggestions > summary', function () {
        const details = this.parentNode;
        const view = ui(panelOf(this));
        view.suggestionsOpen = view.suggestionsOpen || {};
        view.suggestionsOpen[$(details).attr('data-fkey')] = !details.open;
    });

    $(document).on('input', '.oer-align-editor .oer-align-filter', function () {
        const $input = $(this);
        const $panel = panelOf(this);
        ui($panel).filters[$input.attr('data-fkey')] = String($input.val() || '');
        const $box = $input.closest('.oer-align-leaves');
        // The detail's subject, chosen or not (final review of 2b, I1).
        const subject = detailSubject($panel, placement(editorState($panel)));
        if (!subject || subject.id !== String($box.attr('data-subject'))) {
            return;
        }
        const id = $input.attr('id');
        const caret = this.selectionStart;
        $box.replaceWith(renderLeaves($panel, subject, String($box.attr('data-term'))));
        const input = document.getElementById(id);
        if (input) {
            input.focus();
            input.setSelectionRange(caret, caret);
        }
    });

    $(document).on('keydown', '.oer-align-editor .oer-align-filter', function (event) {
        if ('Enter' === event.key) {
            event.preventDefault();
        }
    });

    $(document).on('click', '.oer-align-editor .oer-align-add-course', function () {
        const $button = $(this);
        const $panel = panelOf(this);
        const course = { id: $button.attr('data-id'), title: $button.attr('data-title') };
        setState($panel, addCourse(editorState($panel), course));
        renderEditor($panel);
        announce($panel, t('Curso añadido:') + ' ' + course.title);
    });

    $(document).on('click', '.oer-align-editor .oer-align-remove', function () {
        const $button = $(this);
        const $panel = panelOf(this);
        const kind = $button.attr('data-kind');
        const id = String($button.attr('data-id'));
        const name = $button.attr('data-name');
        let next;
        let removed = 0;
        if ('course' === kind) {
            ({ state: next, removed } = removeCourse(editorState($panel), id));
        } else if ('subject' === kind) {
            ({ state: next, removed } = dropSubject(editorState($panel), id));
        } else {
            next = removeValue(editorState($panel), kind, id);
        }
        // A whole group asks first, with what goes with it (spec B4).
        if (removed > 0 && !window.confirm(
            t('¿Quitar') + ' ' + name + ' ' + t('y sus') + ' ' + removed + ' ' + t('términos?')
        )) {
            return;
        }
        setState($panel, next);
        ui($panel).focus = null;
        renderEditor($panel);
        announce($panel, t('Quitado:') + ' ' + name + (removed ? ' (+' + removed + ')' : ''));
    });

    $(document).on('click', '.oer-align-editor .oer-ae-back', function () {
        showEdit(panelOf(this));
    });

    $(document).on('click', '.oer-align-editor .oer-ae-axis-add', function () {
        const $button = $(this);
        const $panel = panelOf(this);
        const $dim = $panel.find(`.oer-recatalog-dim[data-term="${RELATION}"]`);
        const title = $button.attr('data-title');
        if (addChip($dim, $button.attr('data-id'), title)) {
            announce($panel, t('Añadido:') + ' ' + title);
            $dim.find('.oer-term-search').trigger('focus');
        }
    });

    // The axis chips change the pending count as well (final review B8, I3).
    $(document).on(CHIPS_CHANGED, `.oer-align-editor .oer-recatalog-dim[data-term="${RELATION}"]`, function () {
        renderChrome(panelOf(this));
    });
}
