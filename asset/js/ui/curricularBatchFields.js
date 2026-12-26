import { STAGE, browseRequest, browseRows, browseStatus } from '../core/curriculumBrowse.js';
import { COURSE, SUBJECT, RELATION } from '../core/alignmentTree.js';
import { buildFieldError } from './governanceFields.js';

/**
 * Themes, and course with subject, of the batch form (TASK-108). Native
 * controls filled from `search-terms`, asked for when the field is ticked: the
 * themes are a short list of check boxes, and each select offers the children
 * of the one before it, so the subject is always of the chosen course.
 */

function t(text) {
    return Omeka.jsTranslate(text);
}

function wrapper(term) {
    const el = document.createElement('div');
    el.className = 'oer-governance-field';
    el.dataset.term = term;
    const status = document.createElement('p');
    status.className = 'oer-batch-terms-status';
    status.setAttribute('role', 'status');
    return { el, status, error: buildFieldError() };
}

/** The rows of one list; `status` tells the wait, a failure or an empty answer. */
function fetchRows(url, request, status) {
    const say = (entry) => {
        status.textContent = browseStatus(entry, t);
    };
    say({ status: 'loading' });
    return fetch(`${url}?${new URLSearchParams(request)}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
        .then(({ results }) => {
            say({ status: 'loaded', results });
            return browseRows(results, []);
        })
        .catch(() => {
            say({ status: 'error' });
            return null;
        });
}

export function buildThemeField(url) {
    const { el, status, error } = wrapper(RELATION);
    const group = document.createElement('fieldset');
    const legend = document.createElement('legend');
    legend.textContent = t('Temáticas (tres como máximo)');
    group.append(legend, status);
    el.append(group, error);
    let loaded = false;
    const load = () => {
        if (loaded) {
            return;
        }
        loaded = true;
        fetchRows(url, { dimension: RELATION, browse: 1 }, status).then((rows) => {
            loaded = null !== rows;
            (rows || []).forEach((row) => {
                const label = document.createElement('label');
                label.className = 'oer-batch-term';
                const box = document.createElement('input');
                box.type = 'checkbox';
                box.value = row.id;
                label.append(box, ` ${row.name}`);
                group.appendChild(label);
            });
        });
    };
    return { el, load };
}

export function buildCourseField(url) {
    const { el, status, error } = wrapper(COURSE);
    const levels = [
        { dimension: STAGE, label: t('Etapa'), empty: t('Elige una etapa') },
        { dimension: COURSE, label: t('Curso'), empty: t('Elige un curso') },
        { dimension: SUBJECT, label: t('Materia'), empty: t('Solo el curso, sin materia') }
    ];
    levels.forEach((level) => {
        const label = document.createElement('label');
        level.select = document.createElement('select');
        level.select.dataset.dimension = level.dimension;
        label.append(`${level.label} `, level.select);
        el.appendChild(label);
    });
    el.append(status, error);

    const fill = (index, rows) => {
        const { select, empty } = levels[index];
        select.replaceChildren(new Option(empty, ''), ...rows.map((row) => new Option(row.name, row.id)));
        select.disabled = !rows.length;
    };
    let turn = 0;
    const loadLevel = (index, parentId) => {
        const mine = ++turn;
        levels.slice(index).forEach((level, offset) => fill(index + offset, []));
        const request = index < levels.length && browseRequest(levels[index].dimension, parentId);
        if (!request) {
            status.textContent = '';
            return;
        }
        fetchRows(url, new URLSearchParams(Object.entries(request)
            .map(([name, value]) => (Array.isArray(value) ? [`${name}[]`, value[0]] : [name, value]))), status)
            .then((rows) => {
                // A slow answer for a parent that is no longer chosen is dropped.
                if (mine === turn && rows) {
                    fill(index, rows);
                }
            });
    };
    levels.forEach((level, index) => {
        fill(index, []);
        level.select.addEventListener('change', () => {
            if (index + 1 < levels.length) {
                loadLevel(index + 1, level.select.value);
            }
        });
    });
    return {
        el,
        load: () => {
            if (levels[0].select.disabled) {
                loadLevel(0);
            }
        }
    };
}

/** What the form model reads of either field. */
export function curricularValue(field) {
    if (RELATION === field.dataset.term) {
        return Array.from(field.querySelectorAll('input:checked')).map((box) => box.value);
    }
    const value = (dimension) => field.querySelector(`select[data-dimension="${dimension}"]`).value;
    return { course: value(COURSE), subject: value(SUBJECT) };
}
