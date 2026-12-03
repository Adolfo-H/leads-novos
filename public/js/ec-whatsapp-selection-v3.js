/* EC_WA_SELECTION_HTTP_V3: no Alpine, Livewire or network request needed for selection. */
(() => {
    'use strict';
    if (window.ecWaSelectionV3Installed) return;
    window.ecWaSelectionV3Installed = true;
    const rootSelector = '[data-wa89-selection-v3]';
    function sync(root) {
        const boxes = Array.from(root.querySelectorAll('[data-wa89-phone]'));
        const only = root.querySelector('[data-wa89-only]');
        const count = boxes.filter(box => box.checked).length;
        const label = root.querySelector('[data-wa89-count]');
        if (label) label.textContent = `${count} selecionado(s)`;
        boxes.forEach(box => {
            const item = box.closest('[data-wa89-item]');
            if (!item) return;
            item.classList.toggle('is-selected', box.checked);
            item.hidden = Boolean(only && only.checked && !box.checked);
        });
        const target = root.querySelector('[name="wa89_target"]');
        const confirmed = root.querySelector('[name="wa89_confirm"]');
        const save = root.querySelector('[data-wa89-save]');
        if (save) save.disabled = count === 0 || !target?.value || !confirmed?.checked;
    }
    function updateAll() { document.querySelectorAll(rootSelector).forEach(sync); }
    document.addEventListener('change', event => {
        const root = event.target.closest?.(rootSelector);
        if (root) sync(root);
    });
    document.addEventListener('click', event => {
        const button = event.target.closest?.('[data-wa89-select-all], [data-wa89-clear]');
        if (!button) return;
        const root = button.closest(rootSelector);
        if (!root) return;
        const select = button.hasAttribute('data-wa89-select-all');
        root.querySelectorAll('[data-wa89-phone]').forEach(box => { box.checked = select; });
        const only = root.querySelector('[data-wa89-only]');
        if (!select && only) only.checked = false;
        sync(root);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', updateAll, { once: true });
    else updateAll();
    document.addEventListener('livewire:navigated', updateAll);
    // The result block can arrive later, after a Livewire poll. Never reinitialize checkbox values.
    new MutationObserver(records => {
        for (const record of records) {
            for (const node of record.addedNodes) {
                if (node.nodeType === 1 && (node.matches(rootSelector) || node.querySelector(rootSelector))) {
                    updateAll();
                    return;
                }
            }
        }
    }).observe(document.documentElement, { childList: true, subtree: true });
})();
