/**
 * ADR-0026 §6.4: on a governed REA's native forms the visibility belongs to
 * the curation workflow. The server refuses or normalises it anyway; this
 * only stops offering a control that cannot work.
 *
 * Omeka's markup (spec §17.4): an anchor `a.o-icon-public|private` followed
 * by a hidden `input[name="o:is_public"]`. Omeka's admin.js toggles it from a
 * delegated handler on #content, so a capture-phase listener on the anchor
 * that stops propagation keeps the icon and the hidden value untouched.
 */
export const NOTE = 'La visibilidad la decide el flujo de curación.';

export function lockVisibility(root) {
  const inputs = Array.from(root.querySelectorAll('input[name="o:is_public"], input[name$="[o:is_public]"]'));
  for (const input of inputs) {
    input.setAttribute('aria-disabled', 'true');
    const toggle = input.previousElementSibling;
    if (toggle) {
      toggle.setAttribute('aria-disabled', 'true');
      toggle.setAttribute('title', NOTE);
      toggle.setAttribute('aria-label', NOTE);
      toggle.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
      }, true);
    }
  }
  return inputs.length;
}

if (typeof document !== 'undefined') {
  const run = () => lockVisibility(document);
  if ('loading' === document.readyState) {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
}
