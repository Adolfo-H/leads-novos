/* EC_WA_SELECTION_HTTP_V3: native selection; no Alpine, Livewire or network request needed. */
(() => {
    'use strict';
    if (window.ecWaSelectionV3Installed) return;
    window.ecWaSelectionV3Installed = true;
    const rootSelector = '[data-wa89-selection-v3]';
    const eligible = box => !box.matches(':disabled');
    function sync(root) {
        if (!root.isConnected) return;
        const boxes = Array.from(root.querySelectorAll('[data-wa89-phone]'));
        const only = root.querySelector('[data-wa89-only]');
        const count = boxes.filter(box => eligible(box) && box.checked).length;
        const label = root.querySelector('[data-wa89-count]');
        const text = `${count} selecionado(s)`;
        if (label && label.textContent !== text) label.textContent = text;
        boxes.forEach(box => {
            const item = box.closest('[data-wa89-item]');
            if (!item) return;
            const selected = eligible(box) && box.checked;
            item.classList.toggle('is-selected', selected);
            item.hidden = Boolean(only && only.checked && !selected);
        });
        const target = root.querySelector('[name="wa89_target"]');
        const confirmed = root.querySelector('[name="wa89_confirm"]');
        const save = root.querySelector('[data-wa89-save]');
        const disabled = count === 0 || !target?.value || !eligible(target) || !confirmed?.checked || !eligible(confirmed);
        if (save && save.disabled !== disabled) save.disabled = disabled;
    }
    function updateAll() { document.querySelectorAll(rootSelector).forEach(sync); }
    document.addEventListener('change', event => {
        const root = event.target.closest?.(rootSelector);
        if (root) sync(root);
    });
    document.addEventListener('click', event => {
        const button = event.target.closest?.('[data-wa89-select-all], [data-wa89-clear]');
        if (!button || !eligible(button)) return;
        const root = button.closest(rootSelector);
        if (!root) return;
        const select = button.hasAttribute('data-wa89-select-all');
        root.querySelectorAll('[data-wa89-phone]').forEach(box => { if (eligible(box)) box.checked = select; });
        const only = root.querySelector('[data-wa89-only]');
        if (!select && only) only.checked = false;
        sync(root);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', updateAll, {once:true});
    else updateAll();
    document.addEventListener('livewire:navigated', updateAll);
    // Sync affected roots, including children inserted/removed inside an existing result block.
    new MutationObserver(records => {
        const affected = new Set();
        for (const record of records) {
            const existing = record.target.closest?.(rootSelector);
            // Ignore the counter's own text-only updates.
            if (existing && (record.type === 'attributes' || [...record.addedNodes, ...record.removedNodes].some(node => node.nodeType === 1))) affected.add(existing);
            for (const node of record.addedNodes) {
                if (node.nodeType !== 1) continue;
                if (node.matches(rootSelector)) affected.add(node);
                node.querySelectorAll(rootSelector).forEach(root => affected.add(root));
            }
        }
        affected.forEach(sync);
    }).observe(document.documentElement, {childList:true, subtree:true, attributes:true, attributeFilter:['disabled','checked']});
})();
