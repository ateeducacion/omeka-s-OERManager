import { buildTermSearch } from './termSearch.js';

/**
 * Advanced search (TASK-028 D-5, TASK-096): the filters chosen by typing. Each
 * holds ONE term, because the filter narrows by a single id: either the search
 * box shows, or the chosen term with its «Quitar».
 *
 * A text that was typed but not chosen filters nothing, so the browser's own
 * validation stops the form and says so.
 */
function initTermField(field, form, config) {
    const value = field.querySelector('input[type="hidden"]');
    const chosen = field.querySelector('.oer-search-chosen');
    const title = field.querySelector('.oer-search-chosen-title');
    const remove = field.querySelector('.oer-search-chosen-remove');
    const hint = field.querySelector('.oer-search-hint');
    const course = form.elements.stage;

    const $box = buildTermSearch({
        config,
        dimension: field.dataset.dimension,
        inputId: field.dataset.inputId,
        placeholder: field.dataset.placeholder,
        context: () => (course && course.value ? { level: [course.value] } : {}),
        onPick: (result) => {
            value.value = String(result.id);
            title.textContent = result.title;
            input.setCustomValidity('');
            show();
            remove.focus();
        }
    });
    const box = $box.get(0);
    const input = box.querySelector('input');
    input.setAttribute('aria-describedby', hint.id);
    input.addEventListener('input', () => {
        input.setCustomValidity(input.value.trim()
            ? Omeka.jsTranslate('Elige un término de la lista o borra el texto.')
            : '');
    });

    const show = () => {
        const picked = '' !== value.value;
        chosen.hidden = !picked;
        box.hidden = picked;
        hint.hidden = picked;
    };

    remove.addEventListener('click', () => {
        value.value = '';
        show();
        input.focus();
    });

    // The list floats over the next fields: it closes when the user goes to them.
    const results = box.querySelector('ul');
    const closeOutside = (target) => {
        if (target && !box.contains(target)) {
            results.hidden = true;
        }
    };
    box.addEventListener('focusout', (event) => closeOutside(event.relatedTarget));
    document.addEventListener('pointerdown', (event) => closeOutside(event.target));

    chosen.before(box);
    show();
}

export function initSearchForm(config) {
    const form = document.getElementById('oer-advanced-search');
    if (!form) {
        return;
    }
    form.querySelectorAll('.oer-search-term').forEach((field) => initTermField(field, form, config));
}
