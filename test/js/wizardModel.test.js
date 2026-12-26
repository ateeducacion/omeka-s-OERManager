import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  missing, missingItems, firstIncomplete, summary, savePayload, contentKey, allowsNoCourse, neededToPropose, subReady, reachableSub, nextSub, previousSub, termText, recoverable, storageKey,
  subjectGroups, treeGroups, licenceFor, formatBytes, emptyState, fromItem, withFirstValue, toggledValue, wholeMinutes, typeGroups, blockOpen, axisList, suggestedType, flatTypes, typeMatches, typeLabelParts, moveResource, withResources, mainFileName,
  declaredGroups, applyDeclared, anchoringEmpty,
} from '../../asset/js/core/wizardModel.js';

const schema = { data: [
  { term: 'dcterms:title', label: 'Título', required: true, control: 'text' },
  { term: 'lrmi:learningResourceType', label: 'Tipo de recurso', required: true, control: 'cards' },
  { term: 'dcterms:license', label: 'Licencia', required: false, control: 'licence' },
] };
const required = ['dcterms:title', 'lrmi:learningResourceType'];

function complete() {
  const state = emptyState();
  state.resources = [{ key: 'r1', kind: 'upload', token: 'a'.repeat(32), name: 'clase.elpx' }];
  state.values = { 'dcterms:title': ['Fracciones'], 'lrmi:learningResourceType': ['Vídeo'],
    'dcterms:license': ['https://creativecommons.org/licenses/by-sa/4.0/'] };
  state.stage = { id: 3, title: 'ESO' };
  state.courses = [{ id: 11, title: '1.º ESO' }, { id: 12, title: '2.º ESO' }];
  state.subject = { name: 'Matemáticas', ids: [21, 22] };
  state.teaches = [{ id: 31, title: 'Fracciones', code: 'MAT.1.A.1' }, { id: 32, title: 'b' }, { id: 33, title: 'c' }];
  state.assesses = [{ id: 41, title: 'Criterio' }];
  return state;
}

test('missing mirrors MinimumRule codes and order', () => {
  assert.deepEqual(missing(complete(), required), []);
  assert.deepEqual(missing(emptyState(), required),
    ['resource', 'field:dcterms:title', 'field:lrmi:learningResourceType', 'licence', 'course', 'subject']);
  const blank = complete();
  blank.values['dcterms:title'] = ['   '];
  assert.deepEqual(missing(blank, required), ['field:dcterms:title']);
  assert.deepEqual(missing(complete(), [...required, 'lrmi:assesses']), []);
  const noCriteria = complete();
  noCriteria.assesses = [];
  assert.deepEqual(missing(noCriteria, ['lrmi:assesses']), ['field:lrmi:assesses']);
});

test('«Le falta» items name the field and point at its step', () => {
  const items = missingItems(['resource', 'field:dcterms:title', 'licence', 'course', 'subject', 'field:lrmi:assesses'], schema);
  assert.deepEqual(items.map((i) => [i.label, i.step, i.sub]), [
    ['El recurso: un fichero', 1, null],
    ['Título', 2, null],
    ['La licencia', 2, null],
    ['El curso', 3, 2],
    ['La materia', 3, 3],
    ['Los criterios de evaluación', 3, 5],
  ]);
});

test('the wizard reopens at the first incomplete step', () => {
  assert.deepEqual(firstIncomplete(emptyState(), required), { step: 1, sub: 1 });
  const s = complete();
  s.courses = [];
  s.subject = null;
  assert.deepEqual(firstIncomplete(s, required), { step: 3, sub: 2 });
  assert.deepEqual(firstIncomplete(complete(), required), { step: 4, sub: 1 });
});

test('the summary reads like the prototype', () => {
  assert.equal(summary(complete()), 'Para 1.º ESO y 2.º ESO · Matemáticas · 3 saberes · 1 criterio');
  assert.equal(summary(emptyState()), 'Todavía no has elegido etapa, curso ni materia.');
  const s = emptyState();
  s.stage = { id: 3, title: 'ESO' };
  s.axes = [{ id: 70, title: 'Sostenibilidad' }];
  assert.equal(summary(s), 'ESO · 1 temática');
});

test('the save payload carries values, the resources in order and every anchoring term', () => {
  const s = complete();
  s.id = 100;
  s.axes = [{ id: 70, title: 'x' }];
  assert.deepEqual(savePayload(s, true, 'v1'), {
    id: 100,
    values: s.values,
    resources: [{ key: 'r1', kind: 'upload', token: 'a'.repeat(32) }],
    alignment: {
      'lrmi:educationalLevel': [11, 12], 'schema:about': [21, 22], 'lrmi:teaches': [31, 32, 33],
      'lrmi:assesses': [41], 'dcterms:relation': [70],
    },
    noCourse: false,
    propose: true,
    declaration: 'v1',
  });
  const many = complete();
  many.resources = [
    { key: 'm55', kind: 'media', id: 55, name: 'old.pdf' },
    { key: 'l1', kind: 'url', url: ' https://example.org/r ', error: 'x' },
    many.resources[0],
  ];
  assert.deepEqual(savePayload(many, false).resources, [
    { key: 'm55', kind: 'media', id: 55 },
    { key: 'l1', kind: 'url', url: 'https://example.org/r' },
    { key: 'r1', kind: 'upload', token: 'a'.repeat(32) },
  ]);
  assert.deepEqual(savePayload(emptyState(), false).resources, []);
});

test('a newer local state is offered, an older or identical one is not', () => {
  const local = { savedAt: 2000, state: complete() };
  assert.equal(recoverable(local, 1000), true);
  assert.equal(recoverable(local, 3000), false);
  assert.equal(recoverable(null, 0), false);
  assert.equal(recoverable({ savedAt: 'x' }, 0), false);
  assert.equal(storageKey(7, null), 'oer-wizard:7:new');
  assert.equal(storageKey(7, 100), 'oer-wizard:7:100');
});

test('subjects of several courses are grouped by name', () => {
  const rows = [
    { id: 21, title: 'Matemáticas · 1.º ESO', parentTitle: '1.º ESO' },
    { id: 22, title: 'Matemáticas · 2.º ESO', parentTitle: '2.º ESO' },
    { id: 23, title: 'Lengua · 1.º ESO', parentTitle: '1.º ESO' },
  ];
  assert.deepEqual(subjectGroups(rows), [
    { name: 'Lengua', ids: [23] },
    { name: 'Matemáticas', ids: [21, 22] },
  ]);
});

test('curriculum trees flatten into blocks of selectable terms', () => {
  const trees = [{ subject: { id: 21, title: 'M' }, 'lrmi:teaches': [
    { id: 1, notation: 'A', title: 'Sentido numérico', selectable: false, children: [
      { id: 31, notation: 'MAT.1.A.1', title: 'Fracciones', selectable: true, children: [
        { id: 35, notation: 'MAT.1.A.1.1', title: 'Equivalencia', selectable: true, children: [] },
      ] },
    ] },
  ] }, { subject: { id: 22, title: 'M2' }, 'lrmi:teaches': [
    { id: 2, notation: 'A', title: 'Sentido numérico', selectable: false, children: [
      { id: 31, notation: 'MAT.1.A.1', title: 'Fracciones', selectable: true, children: [] },
    ] },
  ] }];
  assert.deepEqual(treeGroups(trees, 'lrmi:teaches'), [
    { block: 'A · Sentido numérico', items: [
      { id: 31, code: 'MAT.1.A.1', title: 'Fracciones' },
      { id: 35, code: 'MAT.1.A.1.1', title: 'Equivalencia' },
    ] },
  ]);
  assert.deepEqual(treeGroups(trees, 'lrmi:teaches', 'equiv'), [
    { block: 'A · Sentido numérico', items: [{ id: 35, code: 'MAT.1.A.1.1', title: 'Equivalencia' }] },
  ]);
});

test('a licence declared in an eXeLearning package maps to the vocabulary', () => {
  const options = [
    { uri: 'https://creativecommons.org/licenses/by/4.0/', label: 'CC BY 4.0' },
    { uri: 'https://creativecommons.org/licenses/by-sa/4.0/', label: 'CC BY-SA 4.0' },
    { uri: 'https://creativecommons.org/licenses/by-nc-sa/4.0/', label: 'CC BY-NC-SA 4.0' },
    { uri: 'https://creativecommons.org/publicdomain/zero/1.0/', label: 'CC0' },
  ];
  assert.equal(licenceFor('creative commons: attribution - share alike 4.0', options), options[1].uri);
  assert.equal(licenceFor('creative commons: attribution - non commercial - share alike 4.0', options), options[2].uri);
  assert.equal(licenceFor('creative commons: attribution 4.0', options), options[0].uri);
  assert.equal(licenceFor('public domain', options), options[3].uri);
  assert.equal(licenceFor('CC BY-SA 4.0', options), options[1].uri);
  assert.equal(licenceFor('propietary license', options), '');
  assert.equal(licenceFor('', options), '');
});

test('bytes read in the teacher’s units', () => {
  assert.equal(formatBytes(4200000), '4,2 MB');
  assert.equal(formatBytes(64 * 1024 * 1024), '67,1 MB');
  assert.equal(formatBytes(900), '900 bytes');
  assert.equal(formatBytes(0), '');
});

test('a resumed REA becomes the wizard state', () => {
  const state = fromItem({
    id: 100, status: 'Rechazado', rejection: 'Anclaje incompleto', stage: 3,
    values: { 'dcterms:title': ['Fracciones'] },
    media: [
      { id: 55, name: 'clase.elpx', size: 4200, mediaType: 'application/zip', link: false },
      { id: 56, name: 'https://youtu.be/abc', size: 0, mediaType: '', link: true },
    ],
    alignment: {
      'lrmi:educationalLevel': [{ id: 11, title: '2.º ESO' }],
      'schema:about': [{ id: 21, title: 'Matemáticas · 2.º ESO' }],
      'lrmi:teaches': [{ id: 31, title: 'Fracciones' }],
      'dcterms:relation': [{ id: 70, title: 'Sostenibilidad' }],
    },
  });
  assert.equal(state.id, 100);
  assert.equal(state.rejection, 'Anclaje incompleto');
  assert.deepEqual(state.resources, [
    { key: 'm55', kind: 'media', id: 55, name: 'clase.elpx', size: 4200, mediaType: 'application/zip', link: false },
    { key: 'm56', kind: 'media', id: 56, name: 'https://youtu.be/abc', size: 0, mediaType: '', link: true },
  ]);
  assert.deepEqual(state.stage, { id: 3, title: '' });
  assert.deepEqual(state.courses, [{ id: 11, title: '2.º ESO' }]);
  assert.deepEqual(state.subject, { name: 'Matemáticas', ids: [21] });
  assert.deepEqual(state.teaches, [{ id: 31, title: 'Fracciones' }]);
  assert.deepEqual(state.axes, [{ id: 70, title: 'Sostenibilidad' }]);
});

test('a licence is only read from Creative Commons or public-domain wording', () => {
  const options = [{ uri: 'https://creativecommons.org/licenses/by/4.0/' }];
  assert.equal(licenceFor('Copyright, all rights reserved by Departamento X', options), '');
  assert.equal(licenceFor('todos los derechos reservados por el centro', options), '');
  assert.equal(licenceFor('Reconocimiento 4.0', options), options[0].uri);
});

test('a resumed REA without data or media keeps a usable state', () => {
  const state = fromItem({ id: 5, values: [], alignment: [], media: [] });
  assert.deepEqual(state.values, {});
  state.values['dcterms:title'] = ['Nuevo'];
  assert.match(JSON.stringify(savePayload(state, false)), /"dcterms:title":\["Nuevo"\]/);
  assert.deepEqual(state.resources, []);
  assert.deepEqual(missing(state, []).slice(0, 1), ['resource']);
});

test('editing the first value keeps the others', () => {
  assert.deepEqual(withFirstValue(['Ana', 'Luis', 'Eva'], 'Ana María'), ['Ana María', 'Luis', 'Eva']);
  assert.deepEqual(withFirstValue(['Ana', 'Luis'], ''), ['Luis']);
  assert.deepEqual(withFirstValue(undefined, 'Ana'), ['Ana']);
  assert.deepEqual(withFirstValue([], ''), []);
});

test('resource types are grouped by the text before the first colon', () => {
  const groups = typeGroups([
    { value: 'Contenidos multimedia: Vídeos (tutoriales, lecciones, documentales)' },
    { uri: 'https://example.org/t/2', label: 'Actividades: Cuestionario' },
    { value: 'Contenidos multimedia: Podcast' },
    { value: 'Sin categoría' },
    { value: 'Actividades: Juego: de rol' },
  ]);
  assert.deepEqual(groups, [
    { group: 'Contenidos multimedia', items: [
      { value: 'Contenidos multimedia: Vídeos (tutoriales, lecciones, documentales)', label: 'Vídeos (tutoriales, lecciones, documentales)' },
      { value: 'Contenidos multimedia: Podcast', label: 'Podcast' },
    ] },
    { group: 'Actividades', items: [
      { value: 'https://example.org/t/2', label: 'Cuestionario' },
      { value: 'Actividades: Juego: de rol', label: 'Juego: de rol' },
    ] },
    { group: 'Otros', items: [{ value: 'Sin categoría', label: 'Sin categoría' }] },
  ]);
  assert.deepEqual(typeGroups([]), []);
});

test('a block opens with a ticked term, with matches of a search, or when it is the only one', () => {
  const block = { block: 'I. Comunicación', items: [{ id: 1 }, { id: 2 }] };
  assert.equal(blockOpen(block, { checked: [2], query: '', single: false }), true);
  assert.equal(blockOpen(block, { checked: [], query: 'poder', single: false }), true);
  assert.equal(blockOpen(block, { checked: [], query: '', single: true }), true);
  assert.equal(blockOpen(block, { checked: [9], query: '  ', single: false }), false);
  // What the user did with the block wins, except that a search shows its matches.
  assert.equal(blockOpen(block, { checked: [], query: '', single: false, user: true }), true);
  assert.equal(blockOpen(block, { checked: [2], query: '', single: false, user: false }), false);
  assert.equal(blockOpen(block, { checked: [], query: 'x', single: false, user: false }), true);
});

test('axes are filtered without accents, sorted and split by initial letter', () => {
  const axes = [
    { id: 3, title: 'Sostenibilidad', description: 'Medio ambiente' },
    { id: 1, title: 'Arte y acción cultural' },
    { id: 2, title: 'Ámbito digital' },
    { id: 4, title: 'Salud emocional' },
  ];
  assert.deepEqual(axisList(axes, '').map((g) => [g.letter, g.items.map((a) => a.id)]), [['A', [2, 1]], ['S', [4, 3]]]);
  assert.deepEqual(axisList(axes, 'ambito').map((g) => g.items.map((a) => a.id)), [[2]]);
  assert.deepEqual(axisList(axes, 'medio').map((g) => g.items.map((a) => a.id)), [[3]]);
  assert.deepEqual(axisList(axes, 'zzz'), []);
});

// Second review of PR #100: the type is chosen category first, with a suggestion from the file and a search.
const TYPES = [
  { value: 'Contenidos multimedia: Vídeos (tutoriales, lecciones, documentales)' },
  { value: 'Contenidos multimedia: Audio (podcasts educativos, audiolibros, canciones)' },
  { value: 'Documentos y textos: Documentos de texto y PDF' },
  { value: 'Materiales visuales: Infografías' },
  { value: 'Materiales visuales: Fotografías y galerías' },
  { value: 'Contenidos didácticos estructurados: Presentaciones' },
  { value: 'Recursos web: Sitios web recomendados' },
  { value: 'Otros recursos: Archivos comprimidos (conjuntos de recursos)' },
];

// TASK-082: extension → value of the vocabulary, from the module's configuration.
const SUGGEST = {
  mp4: TYPES[0].value, mp3: TYPES[1].value, pdf: TYPES[2].value, jpg: TYPES[4].value, zip: 'Un tipo que ya no existe',
};

test('suggestedType follows the configured extensions, by exact value', () => {
  const s = (name) => suggestedType({ kind: 'upload', name }, TYPES, SUGGEST);
  assert.deepEqual(s('clase.mp4'),
    { group: 'Contenidos multimedia', value: TYPES[0].value, label: 'Vídeos (tutoriales, lecciones, documentales)' });
  assert.equal(s('Guía.de.uso.PDF').value, TYPES[2].value);
  assert.equal(suggestedType({ kind: 'media', name: 'foto.jpg' }, TYPES, SUGGEST).value, TYPES[4].value);
  const flat = [{ value: 'Documento' }, { value: 'Situación u objeto de aprendizaje' }];
  assert.equal(suggestedType({ kind: 'upload', name: 'clase.elpx' }, flat, { elpx: flat[1].value }).label, flat[1].value);
});

test('suggestedType suggests nothing it cannot tell', () => {
  const s = (resource, map = SUGGEST) => suggestedType(resource, TYPES, map);
  assert.equal(s(null), null);
  assert.equal(s({ kind: 'upload', name: 'x.bin' }), null);
  assert.equal(s({ kind: 'upload', name: 'pdf' }), null, 'a name without extension');
  assert.equal(s({ kind: 'upload', name: 'pack.zip' }), null, 'a type that left the vocabulary');
  assert.equal(s({ kind: 'upload', name: 'a.constructor' }), null);
  assert.equal(suggestedType({ kind: 'upload', name: 'clase.mp4' }, TYPES), null, 'nothing configured');
  assert.equal(s({ kind: 'media', name: 'https://ejemplo.es/guia.pdf', link: true }), null, 'a link is not a file');
  assert.equal(s({ kind: 'url', name: 'https://ejemplo.es/guia.pdf' }), null);
});

test('flatTypes: a vocabulary without categories has no menu', () => {
  assert.equal(flatTypes([{ value: 'Documento' }, { value: 'Imagen' }]), true);
  assert.equal(flatTypes(TYPES), false);
  assert.equal(flatTypes([{ value: 'Documento' }, { value: 'Otros: Varios' }]), false);
  assert.equal(flatTypes([]), false);
});

test('typeMatches finds types in every category, ignoring case and accents', () => {
  assert.deepEqual(typeMatches(TYPES, 'infografia').map((m) => m.label), ['Infografías']);
  assert.deepEqual(typeMatches(TYPES, 'VIDEO').map((m) => [m.group, m.label]),
    [['Contenidos multimedia', 'Vídeos (tutoriales, lecciones, documentales)']]);
  // The category name also matches.
  assert.equal(typeMatches(TYPES, 'visuales').length, 2);
  assert.deepEqual(typeMatches(TYPES, '  '), []);
  assert.deepEqual(typeMatches(TYPES, 'zzz'), []);
});

test('typeLabelParts moves the text in brackets to a second line', () => {
  assert.deepEqual(typeLabelParts('Vídeos (tutoriales, lecciones, documentales)'),
    { title: 'Vídeos', hint: 'tutoriales, lecciones, documentales' });
  assert.deepEqual(typeLabelParts('Herramientas autor (Exelearning, etc.)'), { title: 'Herramientas autor', hint: 'Exelearning, etc.' });
  assert.deepEqual(typeLabelParts('Infografías'), { title: 'Infografías', hint: '' });
  // Brackets in the middle stay in the title.
  assert.deepEqual(typeLabelParts('Mapas (conceptuales) y esquemas'), { title: 'Mapas (conceptuales) y esquemas', hint: '' });
});

// Owner's review of PR #100: several files and links per REA, the first one the main one.
test('moveResource moves one entry up or down and never out of the list', () => {
  const list = [{ key: 'a' }, { key: 'b' }, { key: 'c' }];
  assert.deepEqual(moveResource(list, 1, -1).map((r) => r.key), ['b', 'a', 'c']);
  assert.deepEqual(moveResource(list, 1, 1).map((r) => r.key), ['a', 'c', 'b']);
  assert.deepEqual(moveResource(list, 0, -1).map((r) => r.key), ['a', 'b', 'c']);
  assert.deepEqual(moveResource(list, 2, 1).map((r) => r.key), ['a', 'b', 'c']);
  assert.deepEqual(list.map((r) => r.key), ['a', 'b', 'c'], 'the list itself is not changed');
});

test('withResources upgrades a state kept by an earlier version of the wizard', () => {
  const old = { ...emptyState(), resource: { kind: 'upload', token: 't', name: 'a.pdf' } };
  delete old.resources;
  const upgraded = withResources(old);
  assert.deepEqual(upgraded.resources, [{ key: 'r0', kind: 'upload', token: 't', name: 'a.pdf' }]);
  assert.equal('resource' in upgraded, false);
  const keep = { ...emptyState(), resource: { kind: 'keep', name: 'x' } };
  delete keep.resources;
  assert.deepEqual(withResources(keep).resources, [], 'a kept media comes back from the server, by id');
  const current = complete();
  assert.equal(withResources(current), current);
});

test('mainFileName is the first file, for the duplicate warning', () => {
  const s = emptyState();
  assert.equal(mainFileName(s), '');
  s.resources = [{ kind: 'url', url: 'https://a.es' }, { kind: 'upload', name: 'b.pdf' }, { kind: 'media', name: 'c.pdf' }];
  assert.equal(mainFileName(s), 'b.pdf');
  s.resources = [{ kind: 'media', name: 'https://youtu.be/x', link: true }];
  assert.equal(mainFileName(s), '');
});

// Security review (parser differential): an ambiguous authority could name one host to the
// check and another to Omeka's HTTP client, so it is refused on both sides.
// Owner's report on PR #100: «listo para proponer» must agree with the server, which never saves without a title.
test('the title is always required to propose, even if the template does not require it', () => {
  const s = complete();
  s.values['dcterms:title'] = ['  '];
  assert.deepEqual(missing(s, ['lrmi:learningResourceType']), ['field:dcterms:title']);
  assert.deepEqual(missing(s, ['dcterms:title']), ['field:dcterms:title']);
  assert.deepEqual(missingItems(['field:dcterms:title'], schema)[0], { code: 'field:dcterms:title', label: 'Título', step: 2, sub: null });
});

// TASK-080: the anchoring a `.elpx` declares, offered in step ③.
const declared = {
  stage: { id: 1, title: 'Educación Primaria' },
  courses: [{ id: 10, title: '3º Primaria' }, { id: 11, title: '4º Primaria' }],
  subjects: [
    { id: 20, title: 'Matemáticas · 3º Primaria', parentTitle: '3º Primaria' },
    { id: 21, title: 'Matemáticas · 4º Primaria', parentTitle: '4º Primaria' },
    { id: 22, title: 'Ciencias de la Naturaleza · 4º Primaria', parentTitle: '4º Primaria' },
  ],
  teaches: [{ id: 30, title: 'Números', subject: 21 }, { id: 31, title: 'Seres vivos', subject: 22 }, { id: 32, title: 'Suelto', subject: null }],
  assesses: [{ id: 40, title: 'Resolver problemas', subject: 20 }],
  unresolved: 2,
};

test('declaredGroups joins a subject across the declared courses and keeps its own leaves', () => {
  const groups = declaredGroups(declared);
  assert.deepEqual(groups.map((g) => g.name), ['Ciencias de la Naturaleza', 'Matemáticas']);
  const maths = groups[1];
  assert.deepEqual(maths.ids, [20, 21]);
  assert.deepEqual(maths.teaches, [{ id: 30, title: 'Números' }]);
  assert.deepEqual(maths.assesses, [{ id: 40, title: 'Resolver problemas' }]);
  assert.deepEqual(groups[0].teaches, [{ id: 31, title: 'Seres vivos' }]);
});

test('declaredGroups is empty without a resolved subject', () => {
  assert.deepEqual(declaredGroups({ ...declared, subjects: [] }), []);
  assert.deepEqual(declaredGroups(null), []);
});

test('applyDeclared fills stage, courses, one subject and only its leaves', () => {
  const state = emptyState();
  applyDeclared(state, declared, declaredGroups(declared)[1]);
  assert.deepEqual(state.stage, { id: 1, title: 'Educación Primaria' });
  assert.deepEqual(state.courses, [{ id: 10, title: '3º Primaria' }, { id: 11, title: '4º Primaria' }]);
  assert.deepEqual(state.subject, { name: 'Matemáticas', ids: [20, 21] });
  assert.deepEqual(state.teaches, [{ id: 30, title: 'Números' }]);
  assert.deepEqual(state.assesses, [{ id: 40, title: 'Resolver problemas' }]);
});

test('applyDeclared without a subject fills stage and courses and leaves the subject to choose', () => {
  const state = emptyState();
  applyDeclared(state, { ...declared, subjects: [] }, null);
  assert.equal(state.stage.id, 1);
  assert.equal(state.courses.length, 2);
  assert.equal(state.subject, null);
  assert.deepEqual(state.teaches, []);
});

test('anchoringEmpty: the suggestion is offered only before the teacher anchors anything', () => {
  const state = emptyState();
  assert.equal(anchoringEmpty(state), true);
  state.stage = { id: 1, title: 'Educación Primaria' };
  assert.equal(anchoringEmpty(state), false);
});

test('ADR-0044: the reply travels only with a new proposal of a rejected REA', () => {
  const s = { ...emptyState(), reply: ' Arreglado ' };
  assert.equal('reply' in savePayload(s, true), false);
  s.rejection = 'Enlace roto';
  assert.equal(savePayload(s, true).reply, 'Arreglado');
  assert.equal('reply' in savePayload(s, false), false);
});

test('ADR-0044: contentKey tells a changed REA from one given back as it came', () => {
  const s = { ...emptyState(), values: { 'dcterms:title': ['A'] } };
  const before = contentKey(s);
  s.reply = 'x';
  s.values['dcterms:description'] = [''];
  assert.equal(contentKey(s), before);
  s.values['dcterms:title'] = ['B'];
  assert.notEqual(contentKey(s), before);
});

test('TASK-104: a sub-step opens only when it has what it needs', () => {
  const s = emptyState();
  assert.deepEqual([1, 2, 3, 4, 5, 6].map((n) => subReady(s, n)), [true, false, false, false, false, true]);
  assert.equal(reachableSub(s, 3), 1);
  assert.deepEqual(nextSub(s, 1), { sub: 1, need: 'stage' });
  s.stage = { id: 3, title: 'ESO' };
  assert.equal(reachableSub(s, 4), 2);
  assert.deepEqual(nextSub(s, 2), { sub: 2, need: 'course' });
  const done = complete();
  assert.equal(reachableSub(done, 5), 5);
  assert.deepEqual([3, 4, 5, 6].map((n) => nextSub(done, n).sub), [4, 5, 6, 7]);
  assert.equal(previousSub(done, 1), 0);
  assert.equal(previousSub(emptyState(), 6), 1);
});

test('TASK-104: a resource of no course goes from the stage to the themes', () => {
  const s = { ...complete(), noCourse: true, stage: null, courses: [], subject: null, teaches: [], assesses: [] };
  assert.deepEqual(missing(s, ['dcterms:title']), []);
  assert.deepEqual(missing(s, ['schema:about']), ['subject']);
  assert.deepEqual(nextSub(s, 1), { sub: 6 });
  assert.equal(previousSub(s, 6), 1);
  assert.equal(summary(s), 'No corresponde a un curso');
  assert.equal(savePayload(s, true).noCourse, true);
  assert.equal(allowsNoCourse(['dcterms:title']), true);
  assert.equal(allowsNoCourse(['lrmi:educationalLevel']), false);
});

test('TASK-104: a REA rejected without a course is asked for it again', () => {
  const s = fromItem({
    id: 100, status: 'Rechazado', rejection: 'Falta indicar el curso',
    values: { 'dcterms:title': ['Fracciones'], 'dcterms:license': ['CC BY 4.0'] },
    media: [{ id: 55, name: 'clase.pdf' }], alignment: {},
  });
  assert.equal(s.noCourse, false);
  assert.deepEqual(missing(s, []), ['course', 'subject']);
  assert.deepEqual(firstIncomplete(s, []), { step: 3, sub: 1 });
});

test('TASK-104: the fields needed to propose are marked from the start', () => {
  assert.equal(neededToPropose({ term: 'dcterms:license', required: false }), true);
  assert.equal(neededToPropose({ term: 'dcterms:creator', required: false }), false);
  assert.equal(neededToPropose({ term: 'dcterms:creator', required: true }), true);
});

test('TASK-104: a cut title gives way to the full definition, without repeating the code', () => {
  assert.equal(termText({ notation: 'S1', title: 'S1 · Uso de los…', definition: 'Uso de los números' }), 'Uso de los números');
  assert.equal(termText({ notation: 'S1', title: 'S1 · Conteo', definition: 'Largo' }), 'Conteo');
  assert.equal(termText({ notation: '', title: 'Uso de…', definition: '' }), 'Uso de…');
});

test('a list of several values keeps the others, and the minutes are whole (TASK-109)', () => {
  assert.deepEqual(toggledValue(['a', 'other'], 'b', true), ['a', 'other', 'b']);
  assert.deepEqual(toggledValue(['a', 'b'], 'a', true), ['b', 'a']);
  assert.deepEqual(toggledValue(['a', 'other'], 'a', false), ['other']);
  assert.deepEqual(toggledValue(undefined, 'a', false), []);
  assert.deepEqual(['50', '5.6', '', '-3', 'x', '99999'].map(wholeMinutes), ['50', '6', '', '', '', '12000']);
});
