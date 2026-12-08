/* Shared inline-style reconciliation for legacy dark-mode layers. No network or business state. */
(() => {
    'use strict';
    if (window.EcDarkRuntime) { window.EcDarkRuntime.refresh(); return; }
    const layers = new Map();
    // Track only properties we own; do not erase other inline declarations.
    const owned = new Map();
    let frame = null;
    const read = (node, key) => [node.style.getPropertyValue(key), node.style.getPropertyPriority(key)];
    const equal = (a, b) => a[0] === b[0] && a[1] === b[1];
    function isDark() {
        const html = document.documentElement;
        return html.classList.contains('dark') && !['light', 'system'].includes(html.getAttribute('data-ec-appearance'));
    }
    function write(node, key, value) {
        if (equal(read(node, key), value)) return;
        if (value[0]) node.style.setProperty(key, value[0], value[1]);
        else node.style.removeProperty(key);
    }
    function paint() {
        frame = null;
        const dark = isDark();
        const desired = new Map();
        const ordered = [...layers.values()].sort((a, b) => a.priority - b.priority);
        const reports = [];
        // Gather first. Later rules and layers have deterministic precedence.
        for (const layer of ordered) {
            const touched = new Set();
            if (dark) layer.collect((node, declarations) => {
                if (!node?.isConnected) return;
                let props = desired.get(node);
                if (!props) { props = new Map(); desired.set(node, props); }
                for (const [key, value] of Object.entries(declarations)) props.set(key, [value, 'important']);
                touched.add(node);
            });
            reports.push([layer, touched.size]);
        }
        for (const [node, props] of owned) {
            const next = desired.get(node);
            for (const [key, state] of props) {
                if (next?.has(key)) continue;
                // Restore only our own value. A morph or external writer may have replaced it.
                if (equal(read(node, key), state.applied)) write(node, key, state.original);
                props.delete(key);
            }
            if (!props.size) owned.delete(node);
        }
        for (const [node, props] of desired) {
            let states = owned.get(node);
            if (!states) { states = new Map(); owned.set(node, states); }
            for (const [key, value] of props) {
                const current = read(node, key);
                let state = states.get(key);
                if (!state) { state = { original: current, applied: current }; states.set(key, state); }
                else if (!equal(current, state.applied)) state.original = current;
                if (!state.requested || !equal(state.requested, value) || !equal(current, state.applied)) {
                    write(node, key, value);
                }
                state.requested = value;
                // CSSOM may canonicalize colors; record the actual written value.
                state.applied = read(node, key);
            }
        }
        // Discard the synchronous records produced by this reconciliation, not future mutations.
        observer.takeRecords();
        for (const [layer, count] of reports) layer.report?.(dark, count);
    }
    function refresh() { if (frame === null) frame = requestAnimationFrame(paint); }
    function flush() { if (frame !== null) cancelAnimationFrame(frame); paint(); }
    const observer = new MutationObserver(refresh);
    observer.observe(document.documentElement, {subtree:true, childList:true, attributes:true,
        attributeFilter:['class','style','data-ec-appearance','aria-pressed','aria-selected','aria-checked','checked']});
    for (const event of ['change','input','click','livewire:navigated','livewire:updated','DOMContentLoaded']) {
        document.addEventListener(event, refresh, true);
    }
    window.addEventListener('ec-appearance-changed', refresh);
    window.addEventListener('pageshow', refresh);
    window.EcDarkRuntime = {
        register(name, priority, collect, report) { layers.set(name, {priority, collect, report}); refresh(); },
        isDark, refresh, flush
    };
})();
