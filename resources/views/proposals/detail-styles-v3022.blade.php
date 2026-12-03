<style>
/* V30.22 — scoped to proposal detail pages; keeps the existing application shell. */
.ecp .ecp-detail-v3022 {
    --pd-ink:var(--ec-ink,#102e44); --pd-muted:var(--ec-muted,#607487);
    --pd-surface:var(--ec-bg,#fff); --pd-soft:var(--ec-soft,#f4f8fa);
    --pd-border:var(--ec-line,#dce7ed); --pd-accent:var(--ec-teal,#007e73);
    --pd-positive:var(--ec-teal-bg,#eaf7f4); --pd-negative:#9e3b43; --pd-negative-bg:#fff0f0;
    --pd-shadow:0 2px 7px rgba(16,46,68,.035);
    container: proposal-detail / inline-size;
    display:block; color:var(--pd-ink); font-size:14px; min-width:0; padding:0 0 28px;
}
.dark .ecp .ecp-detail-v3022 {--pd-negative:#ffb5ba;--pd-negative-bg:#442b32;--pd-shadow:none;}
.ecp .ecp-detail-v3022 .ecp-detail-top {
    padding:20px 22px; border:1px solid var(--pd-border); border-radius:14px;
    background:var(--pd-surface); box-shadow:var(--pd-shadow); align-items:center; gap:14px;
}
.ecp .ecp-detail-v3022 .ecpd-heading {flex:1 1 360px; min-width:0;}
.ecp .ecp-detail-v3022 .ecp-detail-title {font-size:clamp(20px,2.2vw,28px);line-height:1.3;letter-spacing:-.025em;margin:9px 0 10px;}
.ecp .ecp-detail-v3022 .ecpd-actions {flex:0 1 auto;min-width:0;display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;}
.ecp .ecp-detail-v3022 .ecpd-actions form {margin:0;max-width:100%;}
.ecp .ecp-detail-v3022 .ecpd-meta {display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.ecp .ecp-detail-v3022 .ecpd-meta>.ecp-sub {font-size:13px;margin:0;flex-basis:100%;}
.ecp .ecp-detail-v3022 .ecpd-origin {font-size:11px;font-weight:650;color:var(--pd-muted);padding:4px 8px;border:1px solid var(--pd-border);border-radius:6px;}
.ecp .ecp-detail-v3022 .ecpd-status {display:inline-flex;align-items:center;gap:6px;border:1px solid transparent;border-radius:6px;padding:5px 9px;font-size:12px;line-height:1.35;font-weight:700;max-width:100%;overflow-wrap:anywhere;}
.ecp .ecp-detail-v3022 .ecpd-status::before {content:"";width:6px;height:6px;border-radius:50%;background:currentColor;flex:none;}
.ecp .ecp-detail-v3022 .ecpd-status-positive {color:var(--pd-accent);background:var(--pd-positive);}
.ecp .ecp-detail-v3022 .ecpd-status-negative {color:var(--pd-negative);background:var(--pd-negative-bg);}
.ecp .ecp-detail-v3022 .ecpd-status-attention {color:var(--ec-amber);background:var(--ec-amber-bg);}
.ecp .ecp-detail-v3022 .ecpd-status-progress {color:var(--ec-blue);background:var(--ec-blue-bg);}
.ecp .ecp-detail-v3022 .ecpd-status-neutral {color:var(--pd-muted);background:var(--pd-soft);border-color:var(--pd-border);}
.ecp .ecp-detail-v3022 .ecpd-nav {display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px;margin:14px 0 18px;padding:7px;background:var(--pd-soft);border:1px solid var(--pd-border);border-radius:10px;}
.ecp .ecp-detail-v3022 .ecpd-nav a {display:inline-flex;align-items:center;min-height:36px;padding:7px 11px;color:var(--pd-muted);text-decoration:none;font-size:12px;font-weight:650;border-radius:7px;}
.ecp .ecp-detail-v3022 .ecpd-nav a:hover,.ecp .ecp-detail-v3022 .ecpd-nav a:focus-visible {color:var(--pd-accent);background:var(--pd-surface);}
.ecp .ecp-detail-v3022 .ecpd-nav a:first-child {color:var(--pd-accent);}
.ecp .ecp-detail-v3022 .ecpd-body {display:grid;grid-template-columns:minmax(0,1fr);align-items:start;gap:16px;}
.ecp .ecp-detail-v3022 .ecpd-main,.ecp .ecp-detail-v3022 .ecpd-side,.ecp .ecp-detail-v3022 .ecpd-crm-group {display:grid;grid-template-columns:minmax(0,1fr);align-content:start;gap:16px;min-width:0;}
.ecp .ecp-detail-v3022 .ecpd-side {gap:14px;}
.ecp .ecp-detail-v3022 :is([id^="ec-detail-"],#ec-activity-v305) {scroll-margin-top:100px;}
.ecp .ecp-detail-v3022 .ecp-panel {padding:18px;border-radius:13px;box-shadow:var(--pd-shadow);}
.ecp .ecp-detail-v3022 .ecp-head {gap:8px 12px;padding-bottom:12px;margin-bottom:16px;border-bottom:1px solid var(--pd-border);align-items:flex-start;}
.ecp .ecp-detail-v3022 .ecp-head h2 {font-size:16px;font-weight:750;line-height:1.35;color:var(--pd-ink);overflow-wrap:anywhere;}
.ecp .ecp-detail-v3022 .ecp-head h2::before {content:"";display:inline-block;width:4px;height:14px;vertical-align:-1px;background:var(--pd-accent);border-radius:2px;margin-right:8px;}
.ecp .ecp-detail-v3022 .ecp-summary {grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;}
.ecp .ecp-detail-v3022 .ecp-summary .ecp-value {padding:15px 13px;min-height:105px;border-radius:12px;border:1px solid var(--pd-border);background:var(--pd-soft);}
.ecp .ecp-detail-v3022 .ecp-summary .ecp-value-main {background:var(--pd-positive);border-color:var(--pd-border);}
.ecp .ecp-detail-v3022 .ecp-summary .ecp-value strong {font-size:clamp(18px,1.7vw,25px);line-height:1.3;margin:4px 0 6px;letter-spacing:-.025em;}
.ecp .ecp-detail-v3022 .ecp-label {font-size:12px;color:var(--pd-muted);line-height:1.4;}
.ecp .ecp-detail-v3022 .ecp-sub {font-size:12px;color:var(--pd-muted);line-height:1.5;}
.ecp .ecp-detail-v3022 .ecp-facts {gap:14px 18px;grid-template-columns:repeat(3,minmax(0,1fr));}
.ecp .ecp-detail-v3022 .ecp-facts>div {min-width:0;}
.ecp .ecp-detail-v3022 .ecp-facts dt {font-size:12px;margin-bottom:4px;color:var(--pd-muted);font-weight:550;}
.ecp .ecp-detail-v3022 .ecp-facts dd {font-size:14px;font-weight:650;line-height:1.45;}
.ecp .ecp-detail-v3022 .ecp-scroll {border-radius:8px;overflow-x:auto;min-width:0;}
.ecp .ecp-detail-v3022 .ecp-table {font-size:12px;width:100%;}
.ecp .ecp-detail-v3022 .ecp-table th {font-size:11px;line-height:1.45;padding:10px 9px;white-space:normal;}
.ecp .ecp-detail-v3022 .ecp-table td {padding:10px 9px;vertical-align:top;color:var(--pd-ink);border-bottom:0;}
.ecp .ecp-detail-v3022 .ecp-table .ecp-number {white-space:nowrap;}
.ecp .ecp-detail-v3022 .ecp-table tbody tr:nth-child(even) {background:var(--pd-soft);}
.ecp .ecp-detail-v3022 .ecp-table tbody tr:hover {background:var(--pd-positive);}
.ecp .ecp-detail-v3022 .ecp-doc {border-radius:9px;padding:12px;background:var(--pd-surface);gap:10px;}
.ecp .ecp-detail-v3022 .ecp-doc+.ecp-doc {margin-top:8px;}
.ecp .ecp-detail-v3022 .ecp-block>.ecp-doc+.ecp-doc {margin-top:0;}
.ecp .ecp-detail-v3022 .ecp-doc-name {min-width:0;font-weight:650;}
.ecp .ecp-detail-v3022 .ecp-btn,.ecp .ecp-detail-v3022 .btn {max-width:100%;white-space:normal;text-align:center;min-height:36px;font-size:12px;}
.ecp .ecp-detail-v3022 .ecp-disclosure {border-radius:9px;overflow:hidden;}
.ecp .ecp-detail-v3022 .ecp-disclosure>summary {padding:12px 13px;color:var(--pd-ink);font-size:13px;line-height:1.5;}
.ecp .ecp-detail-v3022 .ecp-disclosure[open]>summary {border-bottom:1px solid var(--pd-border);background:var(--pd-soft);}
.ecp .ecp-detail-v3022 .ecpd-disclosure-body {padding:12px;display:grid;gap:10px;min-width:0;}
.ecp .ecp-detail-v3022 .ecpd-side .ecp-facts {grid-template-columns:minmax(0,1fr);gap:12px;}
.ecp .ecp-detail-v3022 .ecpd-side .ecp-two {grid-template-columns:minmax(0,1fr);gap:10px;}
.ecp .ecp-detail-v3022 .ecpd-side .ecp-head {margin-bottom:12px;}
.ecp .ecp-detail-v3022 .ecpd-side :is(form,.formgrid,fieldset) {min-width:0;max-width:100%;}
.ecp .ecp-detail-v3022 .ecpd-side .formgrid {grid-template-columns:minmax(0,1fr);gap:11px;}
.ecp .ecp-detail-v3022 .ecpd-side label {color:var(--pd-muted);font-size:12px;}
.ecp .ecp-detail-v3022 .ecpd-side :is(input,select,textarea):not([type=checkbox]):not([type=radio]):not([type=hidden]) {background:var(--pd-surface);color:var(--pd-ink);border-color:var(--pd-border);min-width:0;max-width:100%;font:inherit;font-size:13px;}
.ecp .ecp-detail-v3022 .ecpd-side textarea {min-height:78px;}
.ecp .ecp-detail-v3022 .ecpd-side .choice {align-items:flex-start;min-width:0;overflow-wrap:anywhere;}
.ecp .ecp-detail-v3022 .ecpd-side .choice input {flex:none;}
.ecp .ecp-detail-v3022 .ecpd-side fieldset {border:0;padding:0;margin:0;}
.ecp .ecp-detail-v3022 .ecpd-side fieldset legend {font-size:12px;color:var(--pd-muted);font-weight:650;margin-bottom:6px;}
.ecp .ecp-detail-v3022 .ecpd-side .card.help {background:var(--pd-soft);color:var(--pd-muted);border-color:var(--pd-border);padding:13px;box-shadow:none;overflow-wrap:anywhere;}
.ecp .ecp-detail-v3022 .ecpd-decision p {font-size:12px;color:var(--pd-muted);line-height:1.6;}
.ecp .ecp-detail-v3022 #ec-activity-v305 .ecp-block {position:relative;padding-left:14px;gap:8px;}
.ecp .ecp-detail-v3022 #ec-activity-v305 .ecp-block>.ecp-doc {position:relative;border:0;border-left:1px solid var(--pd-border);border-radius:0;padding:0 0 16px 16px;}
.ecp .ecp-detail-v3022 #ec-activity-v305 .ecp-block>.ecp-doc::before {content:"";width:9px;height:9px;border-radius:50%;position:absolute;left:-5px;top:5px;background:var(--pd-accent);box-shadow:0 0 0 3px var(--pd-surface);}
.ecp .ecp-detail-v3022 #ec-activity-v305 .ecp-block>.ecp-doc:last-child {padding-bottom:2px;}
.ecp .ecp-detail-v3022 #ec-activity-v305 .ecp-block>.ecp-doc strong {font-size:13px;}
.ecp .ecp-detail-v3022 .ecp-note {font-size:12px;line-height:1.55;overflow-wrap:anywhere;}
.ecp .ecp-detail-v3022 :is(a,button,summary,input,textarea,select):focus-visible {outline:2px solid var(--pd-accent);outline-offset:2px;}
@container proposal-detail (min-width: 1080px) {
    .ecp .ecp-detail-v3022 .ecpd-body {grid-template-columns:minmax(0,1.95fr) minmax(330px,1fr);gap:18px;}
    .ecp .ecp-detail-v3022 .ecpd-main,.ecp .ecp-detail-v3022 .ecpd-side {gap:16px;}
}
@container proposal-detail (max-width: 670px) {
    .ecp .ecp-detail-v3022 .ecp-summary {grid-template-columns:repeat(2,minmax(0,1fr));}
    .ecp .ecp-detail-v3022 .ecp-summary>.ecp-value-main {grid-column:1/-1;}
    .ecp .ecp-detail-v3022 .ecp-facts,.ecp .ecp-detail-v3022 .ecp-two {grid-template-columns:repeat(2,minmax(0,1fr));}
    .ecp .ecp-detail-v3022 .ecpd-side .ecp-facts,.ecp .ecp-detail-v3022 .ecpd-side .ecp-two {grid-template-columns:minmax(0,1fr);}
    .ecp .ecp-detail-v3022 .ecp-detail-top {padding:16px;}
    .ecp .ecp-detail-v3022 .ecpd-actions {justify-content:flex-start;}
    .ecp .ecp-detail-v3022 .ecp-panel {padding:14px;}
}
@container proposal-detail (max-width: 390px) {
    .ecp .ecp-detail-v3022 .ecp-summary,.ecp .ecp-detail-v3022 .ecp-facts,.ecp .ecp-detail-v3022 .ecp-two {grid-template-columns:minmax(0,1fr);}
}
@media print {
    .ecp .ecp-detail-v3022 .ecpd-body {display:block;}
    .ecp .ecp-detail-v3022 .ecpd-nav,.ecp .ecp-detail-v3022 .ecpd-actions {display:none;}
    .ecp .ecp-detail-v3022 .ecp-panel {box-shadow:none;}
}
</style>
