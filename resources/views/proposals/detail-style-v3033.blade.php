<style>
/* EC_DETAIL_V3033 — visual only. Scope excludes create, pricing and lists. */
.ecp.ecp-detail-shell-v3033 {max-width:1540px;padding-top:12px;padding-bottom:32px;}
.ecp.ecp-detail-shell-v3033 > .tabs {margin:0 0 16px;padding:0 0 10px;gap:4px;align-items:center;}
.ecp.ecp-detail-shell-v3033 > .tabs > a {padding:7px 10px;font-size:12px;}
.ecp.ecp-detail-shell-v3033 > .tabs > .ecpd-new-v3033 {margin-left:auto;color:#fff;background:#00877b;border-color:#00877b;}
.ecp .ecpd-v3033 {--pd-shadow:0 2px 7px rgba(16,46,68,.035);padding-bottom:8px;}
.ecp .ecpd-v3033 .ecp-detail-top {padding:0 0 6px;border:0;background:transparent;box-shadow:none;gap:12px 20px;}
.ecp .ecpd-v3033 .ecpd-heading {flex:1 1 390px;min-width:0;}
.ecp .ecpd-v3033 .ecpd-heading > .ecp-link {display:inline-flex;font-size:12px;margin-bottom:6px;}
.ecp .ecpd-v3033 .ecpd-identity-v3033 {display:flex;align-items:flex-start;gap:12px;min-width:0;}
.ecp .ecpd-v3033 .ecpd-document-icon-v3033 {width:43px;height:43px;display:grid;place-items:center;flex:none;border:1px solid var(--pd-border);border-radius:11px;background:var(--pd-positive);color:var(--pd-accent);}
.ecp .ecpd-v3033 .ecpd-document-icon-v3033 svg {width:23px;height:23px;}
.ecp .ecpd-v3033 .ecpd-title-copy-v3033 {min-width:0;flex:1;}
.ecp .ecpd-v3033 h1.ecp-detail-title {font-size:clamp(21px,2.1vw,30px);line-height:1.17;letter-spacing:-.035em;margin:0 0 6px;color:var(--pd-ink);overflow-wrap:anywhere;}
.ecp .ecpd-v3033 .ecpd-meta {gap:5px 8px;}
.ecp .ecpd-v3033 .ecpd-meta > .ecp-sub {font-size:12px;line-height:1.35;}
.ecp .ecpd-v3033 .ecpd-origin {padding:3px 7px;font-size:11px;}
.ecp .ecpd-v3033 .ecpd-status {font-size:11px;padding:3px 8px;}
.ecp .ecpd-v3033 .ecpd-actions {flex:0 1 auto;gap:7px;}
.ecp .ecpd-v3033 .ecpd-actions .ecp-btn {min-height:38px;}
.ecp .ecpd-v3033 .ecpd-nav {margin:12px 0 14px;padding:0;border:0;border-bottom:1px solid var(--pd-border);border-radius:0;background:transparent;gap:2px 5px;}
.ecp .ecpd-v3033 .ecpd-nav a {border-radius:6px 6px 0 0;border-bottom:2px solid transparent;min-height:38px;padding:8px 11px;}
.ecp .ecpd-v3033 .ecpd-nav a:first-child {background:var(--pd-positive);border-bottom-color:var(--pd-accent);}
.ecp .ecpd-v3033:has(:target) .ecpd-nav a:first-child {background:transparent;color:var(--pd-muted);border-bottom-color:transparent;}
.ecp .ecpd-v3033:has(#ec-detail-overview:target) .ecpd-nav a[href="#ec-detail-overview"],
.ecp .ecpd-v3033:has(#ec-detail-info:target) .ecpd-nav a[href="#ec-detail-info"],
.ecp .ecpd-v3033:has(#ec-detail-calc:target) .ecpd-nav a[href="#ec-detail-calc"],
.ecp .ecpd-v3033:has(#ec-detail-terms:target) .ecpd-nav a[href="#ec-detail-terms"],
.ecp .ecpd-v3033:has(#ec-detail-docs:target) .ecpd-nav a[href="#ec-detail-docs"],
.ecp .ecpd-v3033:has(#ec-detail-crm:target) .ecpd-nav a[href="#ec-detail-crm"],
.ecp .ecpd-v3033:has(#ec-activity-v305:target) .ecpd-nav a[href="#ec-activity-v305"],
.ecp .ecpd-v3033:has(#ecpd-register-v3033:target) .ecpd-nav a[href="#ec-activity-v305"] {background:var(--pd-positive);color:var(--pd-accent);border-bottom-color:var(--pd-accent);}
.ecp .ecpd-v3033 .ecpd-body,.ecp .ecpd-v3033 .ecpd-main,.ecp .ecpd-v3033 .ecpd-side,.ecp .ecpd-v3033 .ecpd-crm-group {gap:12px;}
.ecp .ecpd-v3033 .ecp-panel {padding:14px 16px;border-radius:10px;background:var(--pd-surface);box-shadow:var(--pd-shadow);}
.ecp .ecpd-v3033 .ecp-head {align-items:center;padding-bottom:9px;margin-bottom:11px;gap:6px 10px;}
.ecp .ecpd-v3033 .ecp-head h2 {font-size:15px;letter-spacing:-.012em;line-height:1.35;}
.ecp .ecpd-v3033 .ecp-head h2::before {height:12px;width:3px;vertical-align:0;margin-right:7px;}
.ecp .ecpd-v3033 .ecp-sub {font-size:12px;line-height:1.45;}
.ecp .ecpd-v3033 .ecp-label {font-size:11px;line-height:1.35;margin-bottom:4px;}
.ecp .ecpd-v3033 .ecp-summary {gap:8px;}
.ecp .ecpd-v3033 .ecpd-summary-v3033 {grid-template-columns:repeat(2,minmax(0,1fr));}
.ecp .ecpd-v3033 .ecp-summary .ecp-value {padding:12px;min-height:88px;border-radius:10px;background:var(--pd-surface);}
.ecp .ecpd-v3033 .ecp-summary .ecp-value-main {background:var(--pd-positive);}
.ecp .ecpd-v3033 .ecp-summary .ecp-value strong {font-size:clamp(16px,1.55vw,22px);line-height:1.25;letter-spacing:-.025em;margin:4px 0;}
.ecp .ecpd-v3033 .ecpd-summary-v3033 .ecpd-state-value-v3033 strong {font-size:15px;overflow-wrap:anywhere;}
.ecp .ecpd-v3033 .ecp-summary .ecp-value-main .ecp-sub {color:var(--pd-muted);}
.ecp .ecpd-v3033 .ecp-facts {gap:10px 16px;}
.ecp .ecpd-v3033 .ecp-facts dt {font-size:11px;margin-bottom:3px;}
.ecp .ecpd-v3033 .ecp-facts dd {font-size:13px;line-height:1.35;font-weight:650;}
.ecp .ecpd-v3033 .ecp-facts .ecp-link {font-size:12px;overflow-wrap:anywhere;}
.ecp .ecpd-v3033 #ec-detail-calc .ecp-block > .ecp-facts:first-of-type {background:var(--pd-soft);border:1px solid var(--pd-border);border-radius:8px;padding:10px;}
.ecp .ecpd-v3033 .ecp-table {font-variant-numeric:tabular-nums;}
.ecp .ecpd-v3033 .ecp-table th,.ecp .ecpd-v3033 .ecp-table td {padding:8px 9px;}
.ecp .ecpd-v3033 .ecp-table td {border-top:1px solid var(--pd-border);}
.ecp .ecpd-v3033 .ecp-table tbody tr:nth-child(even) {background:var(--pd-soft);}
.ecp .ecpd-v3033 .ecp-table tbody tr.ecpd-tier-applied-v3033 {background:var(--pd-positive);}
.ecp .ecpd-v3033 .ecp-table tbody tr.ecpd-tier-applied-v3033 td:first-child {color:var(--pd-accent);}
.ecp .ecpd-v3033 .ecp-doc {padding:10px;gap:8px;}
.ecp .ecpd-v3033 .ecp-doc-name {min-width:0;overflow-wrap:anywhere;}
.ecp .ecpd-v3033 .ecp-block {gap:8px;}
.ecp .ecpd-v3033 .ecp-spaced {margin-top:10px;}
.ecp .ecpd-v3033 .ecp-note {padding:9px 11px;line-height:1.5;}
.ecp .ecpd-v3033 .ecp-disclosure > summary {padding:9px 11px;font-size:12px;}
.ecp .ecpd-v3033 .ecpd-disclosure-body {padding:10px;}
.ecp .ecpd-v3033 .ecpd-side .ecp-facts {gap:8px;}
.ecp .ecpd-v3033 .ecpd-side .ecp-head {margin-bottom:9px;}
.ecp .ecpd-v3033 .ecpd-side .card.help {padding:10px;}
.ecp .ecpd-v3033 .ecpd-side .ecp-facts > div + div {border-top:1px solid var(--pd-border);padding-top:8px;}
.ecp .ecpd-v3033 .ecpd-side .ecp-chip {white-space:normal;}
.ecp .ecpd-v3033 .ecpd-side #ec-activity-v305 > .ecp-block {max-height:290px;overflow:auto;padding:4px 4px 3px 16px;scrollbar-width:thin;}
.ecp .ecpd-v3033 .ecpd-main-pair-v3033,.ecp .ecpd-v3033 .ecpd-management-v3033,.ecp .ecpd-v3033 .ecpd-ops-v3033 {display:grid;grid-template-columns:minmax(0,1fr);gap:12px;align-items:start;min-width:0;}
.ecp .ecpd-v3033 .ecpd-management-v3033 {grid-column:1/-1;}
.ecp .ecpd-v3033 .ecpd-ops-v3033:empty {display:none;}
.ecp .ecpd-v3033 .ecpd-ops-v3033:not(:has(> section)) {display:none;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 > :only-child {grid-column:1/-1;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .ecp-facts {grid-template-columns:repeat(2,minmax(0,1fr));}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .ecp-facts > div {padding:8px;background:var(--pd-soft);border-radius:7px;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .formgrid {gap:10px;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 fieldset {border:0;padding:0;margin:0;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 fieldset legend {font-size:12px;font-weight:650;color:var(--pd-muted);}
.ecp .ecpd-v3033 .ecpd-ops-v3033 :is(input,select,textarea):not([type=checkbox]):not([type=radio]):not([type=hidden]) {background:var(--pd-surface);color:var(--pd-ink);border-color:var(--pd-border);min-width:0;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 label {color:var(--pd-muted);}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .choice {align-items:flex-start;overflow-wrap:anywhere;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .choice input {flex:none;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 textarea {min-height:82px;}
.ecp .ecpd-v3033 .ecpd-ops-v3033 .ecpd-advanced-v3033 > div {padding:0 11px 11px;}
.ecp .ecpd-v3033 [id^="ecpd-"] {scroll-margin-top:100px;}
.ecp .ecpd-v3033 #ecpd-related-v3033 table {min-width:650px;}
.ecp .ecpd-v3033 .ecpd-new-v3033:focus-visible,.ecp .ecpd-v3033 [tabindex="0"]:focus-visible {outline:2px solid var(--pd-accent);outline-offset:2px;}
@container proposal-detail (min-width: 760px) {
    .ecp .ecpd-v3033 .ecpd-ops-v3033 {grid-template-columns:repeat(2,minmax(0,1fr));}
}
@container proposal-detail (min-width: 1050px) {
    .ecp .ecpd-v3033 .ecpd-body {grid-template-columns:minmax(0,1.75fr) minmax(315px,1fr);gap:14px;}
    .ecp .ecpd-v3033 .ecpd-main-pair-v3033 {grid-template-columns:minmax(0,0.85fr) minmax(0,1.15fr);}
    .ecp .ecpd-v3033 .ecpd-summary-v3033 {grid-template-columns:repeat(4,minmax(0,1fr));}
    .ecp .ecpd-v3033 .ecpd-summary-v3033 .ecp-value strong {font-size:clamp(15px,1.25vw,21px);}
    .ecp .ecpd-v3033 .ecpd-summary-v3033 .ecpd-state-value-v3033 strong {font-size:14px;}
    .ecp .ecpd-v3033 .ecpd-main-pair-v3033 .ecp-facts {grid-template-columns:repeat(2,minmax(0,1fr));}
}
@container proposal-detail (max-width: 670px) {
    .ecp .ecpd-v3033 .ecpd-actions {justify-content:flex-start;}
    .ecp .ecpd-v3033 .ecpd-summary-v3033 > .ecp-value-main {grid-column:auto;}
    .ecp .ecpd-v3033 .ecp-panel {padding:12px;}
    .ecp .ecpd-v3033 .ecpd-side #ec-activity-v305 > .ecp-block {max-height:none;}
}
@container proposal-detail (max-width: 390px) {
    .ecp .ecpd-v3033 .ecpd-summary-v3033,.ecp .ecpd-v3033 .ecpd-ops-v3033 .ecp-facts {grid-template-columns:minmax(0,1fr);}
    .ecp .ecpd-v3033 .ecpd-document-icon-v3033 {width:34px;height:34px;}
}
@media print {
    .ecp.ecp-detail-shell-v3033 > .tabs {display:none;}
    .ecp .ecpd-v3033 .ecpd-body,.ecp .ecpd-v3033 .ecpd-ops-v3033 {display:block;}
    .ecp .ecpd-v3033 .ecpd-side #ec-activity-v305 > .ecp-block {max-height:none;overflow:visible;}
    .ecp .ecpd-v3033 .ecp-panel {box-shadow:none;break-inside:avoid;margin-bottom:10px;}
}
</style>
