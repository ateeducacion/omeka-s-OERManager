/**
 * Selector de términos del currículo (TASK-004), extraído de oer-master-view.js
 * en TASK-028. Mantiene el marcado de Chosen de Omeka para integrarse
 * visualmente, pero se alimenta de búsqueda incremental (NFR-004: el árbol no se
 * precarga nunca).
 *
 * `markDirty` y `disableApply` viven aquí, y no en ui/recatalog.js como decía el
 * brief, para que los imports no queden circulares: quien marca una dimensión
 * como modificada es este widget, y el panel solo lo consume.
 */

import { RELATION } from '../core/alignmentTree.js';
import { canAddAxis } from '../core/axisLimit.js';

/**
 * Fired (jQuery) on a dimension whenever its chips change. Since TASK-065
 * part B only the chip selectors left (Etapa, Eje temático) have chips; the
 * curricular terms live in the tree editor's model (ui/alignmentEditor.js).
 */
export const CHIPS_CHANGED = 'oer:chips-changed';

export function disableApply($panel) {
    $panel.find('.oer-recatalog-apply').prop('disabled', true);
}

/**
 * Marca una dimensión como modificada: solo las modificadas se envían al
 * confirmar (las demás no se tocan). Invalida el preview anterior.
 */
export function markDirty($dim) {
    $dim.attr('data-dirty', '1');
    disableApply($dim.closest('.oer-recatalog'));
}

/**
 * Chip de término seleccionado con el marcado de Chosen de Omeka
 * (chosen-container-multi), para integración visual nativa.
 */
export function buildSearchChoice(id, title, justification) {
    const $choice = $('<li>')
        .addClass('search-choice')
        .attr('data-id', id);
    // Justificación IA (TASK-023): viaja oculta con el chip hasta el apply;
    // no se muestra (decisión del propietario).
    if (justification) {
        $choice.attr('data-justification', justification);
    }
    return $choice
        .append($('<span>').text(title))
        .append(
            $('<a>')
                .addClass('search-choice-close')
                .attr('href', '#')
                .attr('role', 'button')
                .attr('aria-label', Omeka.jsTranslate('Quitar'))
        );
}

/**
 * Selector de términos por dimensión. Cada dimensión solo ofrece términos de su
 * propio metadato (la acotación la hace el endpoint search-terms por dimension).
 *
 * `values` son los términos ya elegidos, `[{id, title}]` (TASK-035: los sirve
 * `drawer-details` con la sesión; antes se leían del JSON-LD de `/api`). La
 * Etapa, ayuda que no se guarda, pasa `[]`.
 */
export function buildDimensionSelector(term, label, values, isHelper) {
    const $dim = $('<div>').addClass('oer-recatalog-dim')
        .attr('data-term', term)
        .attr('data-dirty', '0')
        .attr('data-helper', isHelper ? '1' : '0');
    $dim.append($('<label>').text(label));

    const $choices = $('<ul>').addClass('chosen-choices');
    (values || []).forEach((value) => {
        $choices.append(buildSearchChoice(value.id, value.title));
    });
    $choices.append(
        $('<li>').addClass('search-field').append(
            $('<input>')
                .addClass('chosen-search-input oer-term-search')
                .attr('type', 'text')
                .attr('autocomplete', 'off')
                .attr('placeholder', Omeka.jsTranslate('Buscar término…'))
        )
    );

    $dim.append(
        $('<div>').addClass('chosen-container chosen-container-multi')
            .css('width', '100%')
            .append($choices)
            .append($('<div>').addClass('chosen-drop').append($('<ul>').addClass('chosen-results')))
    );
    return $dim;
}

/**
 * Contexto de ancestros para acotar la búsqueda de una dimensión hija
 * (ADR-0022): etapa (ayuda), curso (educationalLevel) y asignatura (about).
 *
 * Los CUATRO términos curriculares tienen cardinalidad múltiple (regla de
 * negocio fijada en PEND-007): un REA con 1º de Primaria y 2º de Bachillerato
 * a la vez es un caso real, no un error de captura. Enviar solo el PRIMER
 * chip de cada dimensión —lo que hacía esta función hasta ahora— dejaba la
 * búsqueda de Materia acotada al primer curso y ciega a los demás: con esos
 * dos cursos, «mat» solo ofrecía Matemáticas de Primaria, nunca Matemáticas
 * II de Bachillerato. El servidor (`CurriculumSearch::searchDimension`)
 * combina los resultados de todos los ids que lleguen aquí.
 */
export function getContext($panel) {
    const ids = chipIdsByTerm($panel);
    return {
        etapa: ids['etapa'] || [],
        level: ids['lrmi:educationalLevel'] || [],
        about: ids['schema:about'] || []
    };
}

/** Ids de los chips puestos hoy en cada dimensión del panel. */
export function chipIdsByTerm($panel) {
    const ids = {};
    $panel.find('.oer-recatalog-dim').each(function () {
        const $dim = $(this);
        ids[$dim.data('term')] = $dim.find('.chosen-choices .search-choice')
            .map(function () { return String($(this).attr('data-id')); })
            .get();
    });
    return ids;
}

/**
 * Segunda línea de un resultado: el linaje que lo desambigua (TASK-028). Los
 * nueve «Matemáticas» del catálogo solo se distinguen por su curso.
 */
function lineageOf(result) {
    return [result.parentTitle, result.block, result.description]
        .filter((part) => part && String(part).trim())
        .join(' · ');
}

function showDrop($container, results, existingIds) {
    const $results = $container.find('.chosen-results').empty();
    (results || []).forEach((result) => {
        const selected = -1 !== existingIds.indexOf(String(result.id));
        // El título va en data-title: el <li> puede llevar segunda línea y
        // tomar su .text() metería el linaje dentro del chip.
        const $item = $('<li>')
            .addClass(selected ? 'result-selected' : 'active-result')
            .attr('data-id', result.id)
            .attr('data-title', result.title)
            .append($('<span>').addClass('oer-term-title').text(result.title));
        const lineage = lineageOf(result);
        if (lineage) {
            $item.append($('<span>').addClass('oer-term-lineage').text(lineage));
        }
        $results.append($item);
    });
    if (!results || !results.length) {
        $results.append($('<li>').addClass('no-results').text(Omeka.jsTranslate('Sin resultados')));
    }
    $container.addClass('chosen-container-active chosen-with-drop');
}

function axesFull($dim) {
    return RELATION === $dim.attr('data-term') && !canAddAxis($dim.find('.chosen-choices .search-choice').length);
}

/** Añade un chip si no estaba ya. Devuelve si lo añadió. */
export function addChip($dim, id, title, justification) {
    if ($dim.find(`.chosen-choices .search-choice[data-id="${id}"]`).length) {
        return false;
    }
    // TASK-086: three axes at most; the server checks again.
    if (axesFull($dim)) {
        return false;
    }
    const $choice = buildSearchChoice(id, title, justification);
    const $field = $dim.find('.search-field');
    // Knowledge and criteria have no search field since TASK-064 slice 4:
    // their chips are appended and chosen in the tree.
    if ($field.length) {
        $field.before($choice);
    } else {
        $dim.find('.chosen-choices').append($choice);
    }
    markDirty($dim);
    $dim.trigger(CHIPS_CHANGED);
    return true;
}

export function initTermPicker(config) {
    let searchTimer = null;

    $(document).on('input focus', '.oer-term-search', function () {
        const $input = $(this);
        const $dim = $input.closest('.oer-recatalog-dim');
        const $container = $input.closest('.chosen-container');
        const term = $dim.data('term');
        const text = String($input.val() || '');
        window.clearTimeout(searchTimer);
        if (text.length < 2) {
            $container.find('.chosen-results').empty();
            $container.removeClass('chosen-with-drop');
            return;
        }
        searchTimer = window.setTimeout(() => {
            // Acotación contextual (ADR-0022): se envían los ancestros elegidos.
            const params = getContext($dim.closest('.oer-recatalog'));
            params.dimension = term;
            params.q = text;
            $.getJSON(config.searchTermsUrl, params).done((response) => {
                const existing = $dim.find('.chosen-choices .search-choice')
                    .map(function () { return String($(this).data('id')); })
                    .get();
                showDrop($container, response.results, existing);
            });
        }, 250);
    });

    $(document).on('blur', '.oer-term-search', function () {
        const $container = $(this).closest('.chosen-container');
        // Retardo para que el click en un resultado se registre antes de cerrar.
        window.setTimeout(() => {
            $container.removeClass('chosen-with-drop chosen-container-active');
        }, 200);
    });

    // Scoped to the chip selectors (Etapa, Eje temático): the tree editor's
    // search boxes (ui/termSearch.js) handle their own results.
    $(document).on('click', '.oer-recatalog-dim .chosen-results .active-result', function () {
        const $result = $(this);
        const $dim = $result.closest('.oer-recatalog-dim');
        const $container = $result.closest('.chosen-container');
        if (axesFull($dim)) {
            $container.find('.chosen-results').empty().append($('<li>').addClass('no-results').attr('role', 'status')
                .text(Omeka.jsTranslate('Un recurso lleva como máximo tres ejes temáticos. Quita uno para añadir otro.')));
            return;
        }
        addChip($dim, $result.data('id'), $result.attr('data-title'));
        $container.find('.oer-term-search').val('').trigger('focus');
        $container.find('.chosen-results').empty();
        $container.removeClass('chosen-with-drop');
    });

    $(document).on('click', '.oer-recatalog .search-choice-close', function (e) {
        e.preventDefault();
        const $choice = $(this).closest('.search-choice');
        const $dim = $choice.closest('.oer-recatalog-dim');
        markDirty($dim);
        $choice.remove();
        $dim.trigger(CHIPS_CHANGED);
    });
}
