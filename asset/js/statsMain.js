/**
 * Statistics page (RF-007, RF-019, TASK-116). The server draws every tab; this
 * only saves a click on the year, shows the open tab and stops a dimension from crossing itself.
 */
export function start(document) {
    const year = document.getElementById('oer-stats-year');
    year?.addEventListener('change', () => year.form.submit());

    // On a narrow screen the tabs scroll sideways.
    document.querySelector('.oer-stats-tabs [aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });

    const a = document.getElementById('oer-stats-cross-a');
    const b = document.getElementById('oer-stats-cross-b');
    if (!a || !b) {
        return;
    }
    const update = () => {
        for (const [select, other] of [[a, b], [b, a]]) {
            for (const option of select.options) {
                option.disabled = option.value === other.value;
            }
        }
    };
    a.addEventListener('change', update);
    b.addEventListener('change', update);
    update();
}

if (typeof document !== 'undefined') {
    start(document);
}
