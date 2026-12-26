/**
 * The wizard to add a REA (TASK-077): its pure model. No DOM, no network, so
 * `node --test` covers it (test/js/wizardModel.test.js).
 *
 * The state is what the teacher has chosen so far:
 * - `resources`: the REA's files and links in order, the first one the main
 *   one (owner's review of PR #100). Each has a `key` and is
 *   `{kind:'upload', token, name, size, mediaType}` or
 *   `{kind:'media', id, name, size, mediaType, link}` (a media the REA has,
 *   which may come from a link). A `{kind:'url', url}` only survives in a
 *   draft kept on this computer before the wizard took files only
 *   (ADR-0025 addendum 2): it is still sent, so the server's refusal names it;
 * - `values`: term => list of strings (step ②);
 * - `stage`, `courses`, `subject` ({name, ids}: one course subject per
 *   course), `teaches`, `assesses`, `axes` (step ③). The stage is navigation
 *   and is never written (ADR-0022).
 *
 * `missing()` mirrors the server's `MinimumRule` code for code: the server
 * checks again, this only lets «Le falta» and the disabled «Guardar y
 * proponer» tell the truth before sending.
 */
import { subjectName } from './alignmentTree.js';

export const COURSE_TERM = 'lrmi:educationalLevel';
export const SUBJECT_TERM = 'schema:about';
export const TEACHES_TERM = 'lrmi:teaches';
export const ASSESSES_TERM = 'lrmi:assesses';
export const AXES_TERM = 'dcterms:relation';
export const LICENCE_TERM = 'dcterms:license';
export const TITLE_TERM = 'dcterms:title';
export const CREATOR_TERM = 'dcterms:creator';
export const HOLDER_TERM = 'dcterms:rightsHolder';

/** Sub-steps of step ③, in order. */
export const SUBS = Object.freeze(['stage', 'course', 'subject', 'teaches', 'assesses', 'axes']);

const ANCHORING = Object.freeze({
  [COURSE_TERM]: (s) => s.courses,
  [SUBJECT_TERM]: (s) => (s.subject ? s.subject.ids.map((id) => ({ id })) : []),
  [TEACHES_TERM]: (s) => s.teaches,
  [ASSESSES_TERM]: (s) => s.assesses,
  [AXES_TERM]: (s) => s.axes,
});

/** Where each anchoring term is chosen: [step, sub-step]. */
const ANCHOR_PLACE = Object.freeze({
  [COURSE_TERM]: 2, [SUBJECT_TERM]: 3, [TEACHES_TERM]: 4, [ASSESSES_TERM]: 5, [AXES_TERM]: 6,
});

const ANCHOR_LABEL = Object.freeze({
  [TEACHES_TERM]: 'Los saberes que trabaja',
  [ASSESSES_TERM]: 'Los criterios de evaluación',
  [AXES_TERM]: 'Las temáticas',
});

export function emptyState() {
  return {
    id: null, status: null, rejection: '', resources: [], values: {},
    stage: null, courses: [], subject: null, teaches: [], assesses: [], axes: [],
    suggested: {}, reply: '', noCourse: false,
  };
}

function filled(list) {
  return (list || []).some((value) => String(value ?? '').trim() !== '');
}

function hasTerm(state, term) {
  if (ANCHORING[term]) {
    return ANCHORING[term](state).length > 0;
  }
  return filled(state.values[term]);
}

/** Missing codes, in MinimumRule's order. */
export function missing(state, requiredTerms) {
  const out = [];
  const anchoring = [];
  if (!(state.resources || []).length) {
    out.push('resource');
  }
  // The title is required to save at all, whatever the template says (owner's report on PR #100).
  if (!hasTerm(state, TITLE_TERM)) {
    out.push('field:' + TITLE_TERM);
  }
  for (const term of requiredTerms || []) {
    if ([TITLE_TERM, LICENCE_TERM, COURSE_TERM, SUBJECT_TERM].includes(term) || hasTerm(state, term)) {
      continue;
    }
    (ANCHORING[term] ? anchoring : out).push('field:' + term);
  }
  if (!hasTerm(state, LICENCE_TERM)) {
    out.push('licence');
  }
  // TASK-104: a resource of no course misses neither, unless the template requires them.
  const needs = (term) => !state.noCourse || (requiredTerms || []).includes(term);
  if (needs(COURSE_TERM) && !hasTerm(state, COURSE_TERM)) {
    out.push('course');
  }
  if (needs(SUBJECT_TERM) && !hasTerm(state, SUBJECT_TERM)) {
    out.push('subject');
  }
  return out.concat(anchoring);
}

/** Whether the wizard may offer «No corresponde a un curso»: not when the template requires one. */
export function allowsNoCourse(requiredTerms) {
  return ![COURSE_TERM, SUBJECT_TERM].some((term) => (requiredTerms || []).includes(term));
}

/** Whether the data field must be filled to propose, as `missing()` counts it. */
export function neededToPropose(field) {
  return Boolean(field.required) || field.term === TITLE_TERM || field.term === LICENCE_TERM;
}

/** What each sub-step of ③ needs chosen before it can be shown, in SUBS' order. */
const SUB_NEEDS = Object.freeze([
  () => true,
  (s) => Boolean(s.stage),
  (s) => s.courses.length > 0,
  (s) => Boolean(s.subject),
  (s) => Boolean(s.subject),
  () => true,
]);

/** Whether sub-step `sub` (1-6) has what it needs. */
export function subReady(state, sub) {
  return SUB_NEEDS[sub - 1](state) && !(state.noCourse && sub > 1 && sub < 6);
}

/** The sub-step that can be shown when `sub` is asked for: itself, or the first one still to answer. */
export function reachableSub(state, sub) {
  let at = Math.min(6, Math.max(1, Number(sub) || 1));
  while (!subReady(state, at)) {
    at -= 1;
  }
  return at;
}

/**
 * Where «Siguiente» leads inside step ③: `{sub}`, or `{sub, need}` when it
 * stays because the current question has no answer yet. Sub 7 is step ④.
 */
export function nextSub(state, sub) {
  if (state.noCourse) {
    return { sub: sub < 6 ? 6 : 7 };
  }
  const need = sub === 1 && !state.stage ? 'stage'
    : sub === 2 && !state.courses.length ? 'course'
      : sub === 3 && !state.subject ? 'subject' : null;
  return need ? { sub, need } : { sub: sub + 1 };
}

/** Where «Atrás» leads inside step ③; 0 is step ②. */
export function previousSub(state, sub) {
  return sub === 1 ? 0 : reachableSub(state, sub - 1);
}

/** «Le falta» rows: what is missing, in the teacher's words, and where to fix it. */
export function missingItems(codes, schema) {
  const labels = Object.fromEntries((schema?.data || []).map((field) => [field.term, field.label]));
  return codes.map((code) => {
    if (code === 'resource') {
      return { code, label: 'El recurso: un fichero', step: 1, sub: null };
    }
    if (code === 'licence') {
      return { code, label: 'La licencia', step: 2, sub: null };
    }
    if (code === 'course') {
      return { code, label: 'El curso', step: 3, sub: 2 };
    }
    if (code === 'subject') {
      return { code, label: 'La materia', step: 3, sub: 3 };
    }
    const term = code.slice('field:'.length);
    if (ANCHOR_PLACE[term]) {
      return { code, label: ANCHOR_LABEL[term] || term, step: 3, sub: ANCHOR_PLACE[term] };
    }
    return { code, label: labels[term] || term, step: 2, sub: null };
  });
}

/** Where a resumed wizard opens: the first incomplete step, else «Revisar». */
export function firstIncomplete(state, requiredTerms) {
  const first = missingItems(missing(state, requiredTerms), null)[0];
  if (!first) {
    return { step: 4, sub: 1 };
  }
  return { step: first.step, sub: first.step === 3 ? reachableSub(state, first.sub) : 1 };
}

function joinAnd(items) {
  if (items.length < 2) {
    return items.join('');
  }
  return items.slice(0, -1).join(', ') + ' y ' + items[items.length - 1];
}

function count(n, one, many) {
  return n + ' ' + (n === 1 ? one : many);
}

/** «Para 1.º y 2.º de ESO · Matemáticas · 3 saberes · 1 criterio». */
export function summary(state) {
  const parts = [];
  if (state.noCourse) {
    parts.push('No corresponde a un curso');
  }
  if (state.courses.length) {
    parts.push('Para ' + joinAnd(state.courses.map((c) => c.title)));
  } else if (state.stage?.title) {
    parts.push(state.stage.title);
  }
  if (state.subject) {
    parts.push(state.subject.name);
  }
  if (state.teaches.length) {
    parts.push(count(state.teaches.length, 'saber', 'saberes'));
  }
  if (state.assesses.length) {
    parts.push(count(state.assesses.length, 'criterio', 'criterios'));
  }
  if (state.axes.length) {
    parts.push(count(state.axes.length, 'temática', 'temáticas'));
  }
  return parts.join(' · ') || 'Todavía no has elegido etapa, curso ni materia.';
}

function ids(list) {
  return [...new Set((list || []).map((x) => Number(x.id)).filter((id) => id > 0))];
}

/**
 * The body of `save`: never the schema, never the status. `declaration` is the
 * version of the responsible declaration the person accepted (TASK-088).
 */
export function savePayload(state, propose, declaration = '') {
  const resources = (state.resources || []).map((r) => (r.kind === 'upload' ? { key: r.key, kind: 'upload', token: r.token }
    : r.kind === 'url' ? { key: r.key, kind: 'url', url: String(r.url || '').trim() }
      : { key: r.key, kind: 'media', id: r.id }));
  return {
    id: state.id,
    values: state.values,
    resources,
    alignment: {
      [COURSE_TERM]: ids(state.courses),
      [SUBJECT_TERM]: state.subject ? [...new Set(state.subject.ids.map(Number))] : [],
      [TEACHES_TERM]: ids(state.teaches),
      [ASSESSES_TERM]: ids(state.assesses),
      [AXES_TERM]: ids(state.axes),
    },
    noCourse: Boolean(state.noCourse),
    propose: Boolean(propose),
    declaration,
    // ADR-0044: the answer to a rejection travels only with the new proposal.
    ...(propose && state.rejection && filled([state.reply]) ? { reply: String(state.reply).trim() } : {}),
  };
}

/** What the REA holds, to tell whether anything changed since it was given back. */
export function contentKey(state) {
  const { values, resources, alignment } = savePayload(state, false);
  const terms = Object.keys(values).filter((term) => filled(values[term])).sort();
  return JSON.stringify([terms.map((term) => [term, values[term]]), resources, alignment]);
}

/** The list with entry `index` moved by `delta` (-1 up, 1 down); a new list, never out of bounds. */
export function moveResource(list, index, delta) {
  const to = index + delta;
  if (to < 0 || to >= list.length) {
    return list.slice();
  }
  const out = list.slice();
  [out[index], out[to]] = [out[to], out[index]];
  return out;
}

/**
 * A state kept in the browser by the wizard before several media (one
 * `resource`): a new upload or link becomes the list; a kept media is left
 * out, since the server sends the REA's media again by id.
 */
export function withResources(state) {
  if (Array.isArray(state.resources)) {
    return state;
  }
  const { resource, ...rest } = state;
  const keep = resource && (resource.kind === 'upload' || resource.kind === 'url');
  return { ...rest, resources: keep ? [{ key: 'r0', ...resource }] : [] };
}

/** The first file's name (not a link), for the duplicate warning. */
export function mainFileName(state) {
  const file = (state.resources || []).find((r) => r.kind === 'upload' || (r.kind === 'media' && !r.link));
  return file ? String(file.name || '') : '';
}

/** localStorage key per user and REA (or «new»). */
export function storageKey(userId, itemId) {
  return 'oer-wizard:' + userId + ':' + (itemId || 'new');
}

/** Whether a locally kept state is newer than what the server has. */
export function recoverable(local, serverTime) {
  return Boolean(local && local.state && Number.isFinite(local.savedAt) && local.savedAt > Number(serverTime || 0));
}

/** Course subjects of several courses, grouped by subject name («Matemáticas» of 1.º and 2.º). */
export function subjectGroups(rows) {
  const byName = new Map();
  for (const row of rows || []) {
    const name = subjectName(row.title, row.parentTitle);
    if (!byName.has(name)) {
      byName.set(name, []);
    }
    byName.get(name).push(Number(row.id));
  }
  return [...byName.entries()]
    .map(([name, list]) => ({ name, ids: list }))
    .sort((a, b) => a.name.localeCompare(b.name, 'es'));
}

function normalise(text) {
  return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
}

/**
 * A curriculum term in full (TASK-104). The curriculum cuts long titles with
 * «…» and starts them with the code, which is shown apart: its definition has
 * the whole text.
 */
export function termText(node) {
  const title = String(node.title || '').trim();
  const prefix = (node.notation || '') + ' · ';
  const short = node.notation && title.startsWith(prefix) ? title.slice(prefix.length).trim() : title;
  const definition = String(node.definition || '').trim();
  return definition && (short.endsWith('…') || !short) ? definition : short;
}

/**
 * Knowledge or criteria of the chosen course subjects, by block, as tick
 * boxes: every selectable term at any depth, once, filtered by `query`.
 */
export function treeGroups(trees, dimension, query = '') {
  const needle = normalise(query).trim();
  const blocks = new Map();
  const seen = new Set();
  const visit = (node, block) => {
    if (node.selectable && !seen.has(node.id)) {
      const text = normalise(node.title + ' ' + (node.definition || '') + ' ' + (node.notation || ''));
      if (!needle || text.includes(needle)) {
        seen.add(node.id);
        block.items.push({ id: node.id, code: node.notation || '', title: termText(node) });
      }
    }
    for (const child of node.children || []) {
      visit(child, block);
    }
  };
  for (const tree of trees || []) {
    for (const root of tree[dimension] || []) {
      const name = [root.notation, termText(root)].filter(Boolean).join(' · ');
      if (!blocks.has(name)) {
        blocks.set(name, { block: name, items: [] });
      }
      if (root.selectable) {
        visit({ ...root, children: [] }, blocks.get(name));
      }
      for (const child of root.children || []) {
        visit(child, blocks.get(name));
      }
    }
  }
  return [...blocks.values()].filter((block) => block.items.length > 0);
}

/** The vocabulary URI for a licence an eXeLearning package declares in words; '' when unsure. */
export function licenceFor(declared, options) {
  const text = normalise(declared);
  if (!text.trim()) {
    return '';
  }
  let code = '';
  if (/all rights reserved|derechos reservados|copyright/.test(text)) {
    return '';
  }
  if (/public domain|dominio publico|cc0/.test(text)) {
    code = 'zero';
  } else if (/creative commons|attribution|reconocimiento|\bcc[ -]?by/.test(text)) {
    const nc = /non.?commercial|no comercial|\bnc\b/.test(text);
    const sa = /share.?alike|compartir igual|\bsa\b/.test(text);
    const nd = /no.?deriv|sin obra derivada|\bnd\b/.test(text);
    code = ['by', nc ? 'nc' : '', sa ? 'sa' : '', nd ? 'nd' : ''].filter(Boolean).join('-');
  }
  if (!code) {
    return '';
  }
  const version = (text.match(/\b(\d\.\d)\b/) || [])[1] || '';
  const matches = (options || []).filter((option) => {
    const uri = String(option.uri || '').toLowerCase();
    return code === 'zero' ? uri.includes('/publicdomain/zero/') : uri.includes('/licenses/' + code + '/');
  });
  const exact = matches.find((option) => !version || String(option.uri).includes('/' + version));
  return (exact || matches[0] || {}).uri || '';
}

export function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n <= 0) {
    return '';
  }
  if (n < 1000) {
    return n + ' bytes';
  }
  const [value, unit] = n < 1e6 ? [n / 1e3, 'KB'] : n < 1e9 ? [n / 1e6, 'MB'] : [n / 1e9, 'GB'];
  return value.toFixed(1).replace('.', ',') + ' ' + unit;
}

/** A resumed REA (the page config's `item`) as wizard state. */
export function fromItem(item) {
  const state = emptyState();
  if (!item) {
    return state;
  }
  const align = item.alignment && !Array.isArray(item.alignment) ? item.alignment : {};
  state.id = item.id;
  state.status = item.status || null;
  state.rejection = item.rejection || '';
  // «No corresponde a un curso» is not stored, and a REA without a course may also have been proposed
  // from its page or by import: `noCourse` stays false and the question is asked again (ADR-0045).
  // PHP sends an empty map as []: string keys set on an Array are lost by JSON.stringify.
  state.values = item.values && !Array.isArray(item.values) ? item.values : {};
  state.resources = (Array.isArray(item.media) ? item.media : [])
    .map((m) => ({ key: 'm' + m.id, kind: 'media', ...m }));
  state.stage = item.stage ? { id: item.stage, title: '' } : null;
  state.courses = (align[COURSE_TERM] || []).map((c) => ({ id: c.id, title: c.title }));
  const subjects = align[SUBJECT_TERM] || [];
  if (subjects.length) {
    const courseTitles = state.courses.map((c) => c.title);
    const name = courseTitles.reduce(
      (title, course) => subjectName(title, course),
      subjects[0].title
    );
    state.subject = { name, ids: subjects.map((s) => s.id) };
  }
  state.teaches = (align[TEACHES_TERM] || []).map((t) => ({ id: t.id, title: t.title }));
  state.assesses = (align[ASSESSES_TERM] || []).map((t) => ({ id: t.id, title: t.title }));
  state.axes = (align[AXES_TERM] || []).map((t) => ({ id: t.id, title: t.title }));
  return state;
}

/** The field shows one value: editing it replaces the first and keeps the others. */
export function withFirstValue(list, value) {
  const rest = (list || []).slice(1);
  return String(value).trim() === '' ? rest : [value, ...rest];
}

/** One box of a list of several values, ticked or not; the other values stay. */
export function toggledValue(list, value, on) {
  const rest = (list || []).filter((item) => item !== value);
  return on ? [...rest, value] : rest;
}

/** Whole minutes from what was typed: '' without a positive number, at most what the server accepts. */
export function wholeMinutes(text) {
  const minutes = Math.round(Number(text));
  return minutes > 0 ? String(Math.min(minutes, 12000)) : '';
}

/**
 * Resource type options grouped by category (owner's review of PR #100): every
 * option of the «Tipos de recursos» vocabulary reads «Categoría: tipo». The card
 * shows the part after the first `: `; the stored value is the whole option.
 */
export function typeGroups(options) {
  const groups = new Map();
  let others = null;
  for (const option of options || []) {
    const text = String(option.label || option.value || option.uri || '');
    const value = option.uri || option.value;
    const at = text.indexOf(': ');
    const name = at > 0 ? text.slice(0, at).trim() : '';
    const item = { value, label: at > 0 ? text.slice(at + 2).trim() : text };
    if (!name) {
      others ??= { group: 'Otros', items: [] };
      others.items.push(item);
      continue;
    }
    if (!groups.has(name)) {
      groups.set(name, { group: name, items: [] });
    }
    groups.get(name).items.push(item);
  }
  return [...groups.values(), ...(others ? [others] : [])];
}

/** Whether no type names a category (TASK-082): then there is no menu to open, only the types. */
export function flatTypes(options) {
  const names = (options || []).map((option) => String(option.label || option.value || option.uri || ''));
  return names.length > 0 && names.every((name) => name.indexOf(': ') <= 0);
}

/**
 * The resource type the file suggests, as `{group, value, label}`, or null
 * (TASK-082, ADR-0038). `map` is the configured extension → value; the value
 * must be one of the vocabulary's, exactly. A link is not a file.
 */
export function suggestedType(resource, options, map) {
  if (!resource || resource.kind === 'url' || resource.link) {
    return null;
  }
  const extension = /.\.([a-z0-9]+)$/.exec(String(resource.name || '').toLowerCase())?.[1];
  if (!extension || !Object.hasOwn(map || {}, extension)) {
    return null;
  }
  for (const { group, items } of typeGroups(options)) {
    const item = items.find((i) => i.value === map[extension]);
    if (item) {
      return { group, value: item.value, label: item.label };
    }
  }
  return null;
}

/**
 * A type's label as a short title and a hint: the text in brackets at the end
 * goes to a second, grey line («Vídeos» · «tutoriales, lecciones…»).
 */
export function typeLabelParts(label) {
  const text = String(label || '').trim();
  const match = /^(.+?)\s*\(([^()]+)\)$/.exec(text);
  return match ? { title: match[1].trim(), hint: match[2].trim() } : { title: text, hint: '' };
}

/**
 * Resource types whose name or category contains `query`, ignoring case and
 * accents, from every category, as `{group, value, label}`.
 */
export function typeMatches(options, query) {
  const needle = normalise(query).trim();
  if (!needle) {
    return [];
  }
  return typeGroups(options).flatMap((group) => group.items
    .filter((item) => normalise(group.group + ' ' + item.label).includes(needle))
    .map((item) => ({ group: group.group, value: item.value, label: item.label })));
}

/**
 * Whether a block of knowledge or criteria is open: with a ticked term, with
 * matches of an active search, or when it is the subject's only block. What
 * the user did with it (`user`) wins, except that a search shows its matches.
 */
export function blockOpen(group, { checked = [], query = '', single = false, user } = {}) {
  if (String(query).trim() && group.items.length > 0) {
    return true;
  }
  if (user !== undefined) {
    return Boolean(user);
  }
  const ticked = new Set((checked || []).map(Number));
  return single || group.items.some((item) => ticked.has(Number(item.id)));
}

/** Thematic axes filtered as you type (accents ignored), sorted and split by initial letter. */
export function axisList(axes, query = '') {
  const needle = normalise(query).trim();
  const sorted = (axes || [])
    .filter((axis) => !needle || normalise(axis.title + ' ' + (axis.description || '')).includes(needle))
    .sort((a, b) => String(a.title).localeCompare(String(b.title), 'es', { sensitivity: 'base' }));
  const letters = new Map();
  for (const axis of sorted) {
    const letter = normalise(axis.title).trim().charAt(0).toUpperCase() || '#';
    if (!letters.has(letter)) {
      letters.set(letter, { letter, items: [] });
    }
    letters.get(letter).items.push(axis);
  }
  return [...letters.values()];
}

/**
 * TASK-080: the anchoring a `.elpx` declares (DeclaredAnchoring), one group per
 * subject as step ③ shows them (a subject joins its course subjects across the
 * declared courses), each with only the knowledge and criteria that hang from
 * it. A leaf of no declared subject is never applied.
 */
export function declaredGroups(suggestion) {
  const groups = subjectGroups(suggestion?.subjects || []);
  const pick = (leaves, ids) => (leaves || [])
    .filter((leaf) => leaf.subject !== null && ids.includes(Number(leaf.subject)))
    .map((leaf) => ({ id: leaf.id, title: leaf.title }));
  return groups.map((group) => ({
    ...group,
    teaches: pick(suggestion.teaches, group.ids),
    assesses: pick(suggestion.assesses, group.ids),
  }));
}

/** Fills step ③ with a declared anchoring: stage, courses and, given one, a subject with its leaves. */
export function applyDeclared(state, suggestion, group) {
  state.noCourse = false;
  state.stage = suggestion.stage ? { id: suggestion.stage.id, title: suggestion.stage.title } : null;
  state.courses = (suggestion.courses || []).map((c) => ({ id: c.id, title: c.title }));
  state.subject = group ? { name: group.name, ids: [...group.ids] } : null;
  state.teaches = group ? group.teaches.map((x) => ({ ...x })) : [];
  state.assesses = group ? group.assesses.map((x) => ({ ...x })) : [];
  return state;
}

/** The declared anchoring is offered only while step ③ is untouched. */
export function anchoringEmpty(state) {
  return !state.noCourse && !state.stage && !state.courses.length && !state.subject && !state.teaches.length && !state.assesses.length;
}
