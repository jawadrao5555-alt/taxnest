{{-- Keep these phone-only refinements inside the offline-cached Waiter document. --}}
<style>
@media screen and (max-width: 767px) {
    [data-tn-waiter-document] {
        --waiter-accent: #89490e;
        --waiter-surface: #fff;
        --waiter-line: #d5dfda;
        --waiter-muted: #51645f;
        --waiter-selection: #fff0d8;
        padding: .75rem;
        overflow-wrap: anywhere;
        font-variant-numeric: tabular-nums;
    }
    html.dark [data-tn-waiter-document] {
        --waiter-accent: #ffcd8e;
        --waiter-surface: #172031;
        --waiter-line: #435168;
        --waiter-muted: #c3cfda;
        --waiter-selection: #452a15;
    }
    [data-tn-waiter-document] button { min-height: 44px; touch-action: manipulation; }
    [data-tn-waiter-document] :is(input, select, textarea, button) { min-width: 0; max-width: 100%; }
    [data-tn-waiter-document] .tn-waiter-mobile-icon-button { min-width: 44px; }

    .tn-waiter-mobile-heading { gap: .625rem; margin-bottom: .75rem; }
    .tn-waiter-mobile-heading h1 { font-size: 1.25rem; line-height: 1.25; }
    [data-tn-native-product="waiter"] .tn-waiter-mobile-heading > div:first-child {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: .25rem .625rem;
    }
    [data-tn-native-product="waiter"] .tn-waiter-native-brand { font-size: 1.0625rem; }
    [data-tn-native-product="waiter"] .tn-waiter-mobile-heading h1 { font-size: .8125rem; color: var(--waiter-muted); }
    .tn-waiter-mobile-heading p:last-child { color: var(--waiter-muted); }
    .tn-waiter-mobile-heading .tn-waiter-mobile-actions { width: 100%; }
    .tn-waiter-mobile-heading a { display: inline-flex; align-items: center; flex-wrap: wrap; gap: .25rem; }
    .tn-waiter-mobile-heading [data-video="waiter-my-orders"] { flex: 1 0 auto; }
    .tn-waiter-mobile-heading [data-video="waiter-my-orders"] span { background: #ffdeaa; color: #572f07; }
    .tn-waiter-categories { padding: .25rem; }

    /* A table tap still opens the existing action chooser for occupied tables. */
    .tn-waiter-table-grid { grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr)); }
    .tn-waiter-table-grid button {
        min-height: 5rem;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        padding: .75rem;
        text-align: start;
        border-width: 1px;
        border-color: var(--waiter-line);
        background: var(--waiter-surface);
    }
    .tn-waiter-table-grid button > span { max-width: 100%; font-size: .8125rem; line-height: 1.4; }
    .tn-waiter-table-grid button > span:first-child { font-size: 1.0625rem; }
    .tn-waiter-table-grid button > span:nth-child(2) { color: var(--waiter-muted); font-weight: 500; }
    .tn-waiter-table-grid .tn-waiter-status {
        margin-top: .375rem;
        border-radius: .5rem;
        padding: .125rem .5rem;
        background-color: #d9f4e8;
        color: #075641;
        text-transform: capitalize;
    }
    .tn-waiter-table-grid [data-table-status="occupied"] .tn-waiter-status { background: #ffe1df; color: #912320; }
    .tn-waiter-table-grid [data-table-status="reserved"] .tn-waiter-status { background: #ffedc1; color: #80430b; }
    html:not(.dark) .tn-waiter-table-grid button[data-table-status="occupied"] > span:not(:nth-child(2)) { color: #98242a; }
    html:not(.dark) .tn-waiter-tables [data-table-status] span { color: inherit; }
    html:not(.dark) .tn-waiter-tables [data-table-status="occupied"] { color: #98242a; }
    html:not(.dark) .tn-waiter-tables [data-table-status="occupied"] .bg-red-600 { color: white; }
    html:not(.dark) .tn-waiter-tables [data-table-status="available"] { color: #075641; }
    html:not(.dark) .tn-waiter-tables [data-table-status="reserved"] { background: #fff4db; border-color: #edc179; color: #80430b; }
    .tn-waiter-table-grid button[aria-current="true"] {
        border-color: var(--waiter-accent);
        box-shadow: inset 0 0 0 1px var(--waiter-accent);
        background: var(--waiter-selection);
    }
    .tn-waiter-table-grid button[aria-current="true"] > span:first-child::after { content: ' ✓'; color: var(--waiter-accent); }

    .tn-waiter-mobile-order { min-width: 0; padding: .75rem; gap: .625rem; border-color: var(--waiter-line); }
    .tn-waiter-mobile-order button[aria-pressed="false"],
    .tn-waiter-mobile-order button[aria-expanded]:not([data-video]) { color: var(--waiter-muted); }
    .tn-waiter-mobile-order h2 { text-transform: none; letter-spacing: normal; font-size: 1.125rem; color: var(--waiter-muted); }
    .tn-waiter-mobile-order :is([data-video="waiter-choose-table"], [data-video="waiter-send-order"]) {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: .625rem;
        padding-inline: .75rem;
        min-height: 52px;
        border-style: solid;
    }
    .tn-waiter-mobile-order button[data-video="waiter-choose-table"] { border-width: 1px; }
    .tn-waiter-symbol { display: block; flex: none; }
    .tn-waiter-lines { padding: .25rem; margin-inline: -.25rem; max-height: max(9rem, 32vh); }
    .waiter-cart-line { padding: .375rem .5rem; background: var(--waiter-surface); border-color: var(--waiter-line); }
    .waiter-cart-line > div:first-child > span { font-size: .9375rem; }
    .tn-waiter-mobile-quantity { margin-top: .25rem; }
    .tn-waiter-mobile-quantity > div:first-child { gap: .125rem; }
    .tn-waiter-mobile-quantity > div:first-child span { min-width: 1.75rem; width: auto; }
    .tn-waiter-mobile-quantity > div:last-child { margin-inline-start: auto; }
    .tn-waiter-total > div { gap: .375rem; flex-wrap: wrap; }
    .tn-waiter-total > div > span:first-child { color: var(--waiter-muted); }
    .tn-waiter-total > div > span:last-child { margin-inline-start: auto; }
    html:not(.dark) [data-tn-waiter-document] button[data-video="waiter-send-order"]:not(:disabled) { background: #89490e; }
    html:not(.dark) [data-tn-waiter-document] button[data-video="waiter-send-order"]:not(:disabled):active { background: #663405; }
    [data-tn-waiter-document] .tn-waiter-mobile-order button[data-video="waiter-send-order"]:disabled { opacity: 1; color: var(--waiter-muted); background: var(--waiter-line); }
    [data-tn-waiter-document] .tn-waiter-mobile-order button[data-video="waiter-send-order"][aria-busy="true"] { background: #604019; color: white; }

    /* Anchor the existing printer feed to the top of the scroll area. */
    [data-tn-waiter-document] [data-kot-status-banner] {
        position: sticky;
        top: 0;
        width: 100%;
        margin-bottom: .625rem;
        padding: .375rem;
        box-shadow: 0 2px 8px #14281e14;
    }
    [data-tn-waiter-document] [data-kot-status-banner] ul { max-height: min(23vh, 8rem); }
    [data-tn-waiter-document] [data-kot-status-banner] li { font-size: .875rem; line-height: 1.4; }
    [data-tn-waiter-document] [data-kot-status-banner] li > div[dir] { font-size: .8125rem; font-weight: 500; }
    [data-tn-waiter-document] [data-kot-action-required] { margin: 0 0 .625rem; background: #a82230; }
    [data-tn-waiter-document] [data-kot-action-required] p { font-size: .875rem; line-height: 1.4; }
    .tn-waiter-mobile-dialog h3 + button { min-width: 44px; font-size: 1.25rem; }
    .tn-waiter-mobile-dialog .relative > .bg-teal-600:first-child { padding: .625rem 1rem; gap: .5rem; background: #10463d; }
    .tn-waiter-mobile-dialog .relative > .overflow-y-auto { min-height: 0; overscroll-behavior: contain; }
    .tn-waiter-feedback {
        width: min(26rem, calc(100vw - 1.5rem));
        bottom: calc(.75rem + env(safe-area-inset-bottom, 0px));
        text-align: center;
        pointer-events: none;
    }
}
</style>
