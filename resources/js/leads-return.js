/* DOSSIE_RETORNO_LEADS_V60 — tab-local return to the exact list and originating dossier. */
const ORIGIN_KEY = 'ec.prospector.leads.return.v60';
const RESTORE_KEY = 'ec.prospector.leads.restore.v60';
const MAX_AGE_MS = 2 * 60 * 60 * 1000;
let frame = null;
const normalized = path => path.replace(/\/$/, '');
const isLeadsPage = path => normalized(path) === '/leads';
const isCompanyDossier = path => /^\/empresas\/[^/]+\/?$/.test(path);

function validContext(context) {
    if (!context || typeof context !== 'object') return false;
    if (typeof context.url !== 'string' || typeof context.dossier !== 'string' || !Number.isFinite(context.savedAt)) return false;
    if (Date.now() - context.savedAt > MAX_AGE_MS || context.savedAt > Date.now() + 60000) return false;
    try {
        const list = new URL(context.url), dossier = new URL(context.dossier);
        return list.origin === window.location.origin && dossier.origin === list.origin
            && isLeadsPage(list.pathname) && isCompanyDossier(dossier.pathname);
    } catch (_) { return false; }
}
function remove(key) {
    try { window.sessionStorage.removeItem(key); } catch (_) { /* unavailable */ }
}
function storedContext(key) {
    try {
        const data = JSON.parse(window.sessionStorage.getItem(key));
        if (validContext(data)) return data;
        remove(key);
    } catch (_) { remove(key); }
    return null;
}
function saveLeadsPosition(target) {
    if (!isLeadsPage(window.location.pathname) || !isCompanyDossier(target.pathname)) return;
    const container = document.querySelector('.ec-main');
    const context = {url: window.location.href, dossier: target.href, savedAt: Date.now(),
        windowY: window.scrollY, containerY: container ? container.scrollTop : 0};
    remove(RESTORE_KEY);
    try { window.sessionStorage.setItem(ORIGIN_KEY, JSON.stringify(context)); } catch (_) { /* fallback link */ }
}
function cancelRestore() {
    if (frame !== null) window.cancelAnimationFrame(frame);
    frame = null;
}
function restoreScroll() {
    const context = storedContext(RESTORE_KEY);
    if (!context) return;
    cancelRestore();
    remove(RESTORE_KEY);
    if (!isLeadsPage(window.location.pathname) || context.url !== window.location.href) return;
    // One restoration after two frames, never a delayed jump after manual scrolling.
    frame = window.requestAnimationFrame(() => {
        frame = window.requestAnimationFrame(() => {
            frame = null;
            if (window.location.href !== context.url) return;
            window.scrollTo({top: Math.max(0, Number(context.windowY) || 0), behavior: 'instant'});
            const container = document.querySelector('.ec-main');
            if (container) container.scrollTop = Math.max(0, Number(context.containerY) || 0);
        });
    });
}
function onNavigation() {
    restoreScroll();
    const context = storedContext(ORIGIN_KEY);
    if (context && normalized(new URL(context.dossier).pathname) !== normalized(window.location.pathname)) remove(ORIGIN_KEY);
}

document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!anchor || (anchor.target && anchor.target.toLowerCase() !== '_self') || anchor.hasAttribute('download')) return;
    if (anchor.matches('[data-ec-return-leads]')) {
        const context = storedContext(ORIGIN_KEY);
        remove(ORIGIN_KEY);
        if (!context || !isCompanyDossier(window.location.pathname)
            || normalized(new URL(context.dossier).pathname) !== normalized(window.location.pathname)) return;
        event.preventDefault();
        try { window.sessionStorage.setItem(RESTORE_KEY, JSON.stringify(context)); } catch (_) { /* fallback */ }
        window.location.assign(context.url);
        return;
    }
    try {
        const target = new URL(anchor.href, window.location.href);
        if (target.origin === window.location.origin) saveLeadsPosition(target);
    } catch (_) { /* not an internal link */ }
}, true);
for (const event of ['wheel', 'touchstart', 'pointerdown', 'keydown', 'livewire:navigating']) {
    document.addEventListener(event, cancelRestore, {capture: true, passive: true});
}
window.addEventListener('pagehide', cancelRestore);
window.addEventListener('pageshow', event => { if (event.persisted) onNavigation(); });
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', onNavigation, {once:true});
else onNavigation();
document.addEventListener('livewire:navigated', onNavigation);
