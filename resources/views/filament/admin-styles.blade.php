<style>
    /* ---- Shared with CloudBill's admin (copied from cloud-bill resources/views/filament/admin-styles.blade.php): same layouts, cards and tables. ---- */
    /* Tables: the row actions column stays visible while the other columns scroll horizontally. */
    .fi-ta-table th.fi-ta-actions-header-cell,
    .fi-ta-table td.fi-ta-cell:has(> .fi-ta-actions) {
        position: sticky; right: 0; z-index: 2;
        background-color: #fff;
        box-shadow: inset 1px 0 0 var(--gray-200);
    }
    .fi-ta-table tr:hover td.fi-ta-cell:has(> .fi-ta-actions) { background-color: var(--gray-50); }
    /* A row whose action menu is open sits above the next rows' pinned cells, so the menu is never covered. */
    .fi-ta-table td.fi-ta-cell:has(> .fi-ta-actions):focus-within,
    .fi-ta-table td.fi-ta-cell:has(> .fi-ta-actions):has(.fi-dropdown-panel:not([style*="display: none"])) { z-index: 30; }
    .fi-ta-table tr:has(.fi-dropdown-panel:not([style*="display: none"])) { position: relative; z-index: 30; }
    .dark .fi-ta-table th.fi-ta-actions-header-cell,
    .dark .fi-ta-table td.fi-ta-cell:has(> .fi-ta-actions) { background-color: var(--gray-900); box-shadow: inset 1px 0 0 rgb(255 255 255 / .1); }
    .dark .fi-ta-table tr:hover td.fi-ta-cell:has(> .fi-ta-actions) { background-color: var(--gray-800); }
    .fi-ta-table th, .fi-ta-table td { white-space: nowrap; }
    /* One row height for every table: 10px above and below each cell's content (Filament's default is 16px). */
    .fi-ta-table .fi-ta-text, .fi-ta-table .fi-ta-image, .fi-ta-table .fi-ta-icon, .fi-ta-table .fi-ta-toggle,
    .fi-ta-table .fi-ta-text-input, .fi-ta-table .fi-ta-checkbox, .fi-ta-table .fi-ta-color, .fi-ta-table .fi-ta-select { padding-top: .625rem; padding-bottom: .625rem; }
    .fi-ta-table td.fi-ta-cell > .fi-ta-actions { padding-top: .5rem; padding-bottom: .5rem; }

    /* Customer profile card */
    .cb-card { background: #fff; border: 1px solid var(--gray-200); border-radius: .75rem; overflow: hidden; }
    .dark .cb-card { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
    .cb-card-head { display: flex; gap: 1rem; align-items: flex-start; padding: 1.5rem; }
    .cb-avatar { flex: none; width: 3.5rem; height: 3.5rem; border-radius: 9999px; display: grid; place-items: center;
        font-weight: 600; font-size: 1.125rem; color: var(--primary-700); background: var(--primary-100); }
    .dark .cb-avatar { color: var(--primary-200); background: color-mix(in oklab, var(--primary-500) 25%, transparent); }
    .cb-head-text { min-width: 0; }
    .cb-name { font-size: 1.125rem; font-weight: 600; line-height: 1.4; color: var(--gray-950); overflow-wrap: anywhere; }
    .dark .cb-name { color: #fff; }
    .cb-sub { font-size: .875rem; color: var(--gray-500); }
    .cb-chips, .cb-tags { display: flex; flex-wrap: wrap; gap: .375rem; margin-top: .625rem; }
    .cb-chip, .cb-tag { font-size: .75rem; line-height: 1rem; padding: .25rem .5rem; border-radius: .375rem;
        background: var(--gray-100); color: var(--gray-700); }
    .dark .cb-chip, .dark .cb-tag { background: rgb(255 255 255 / .06); color: var(--gray-300); }
    .cb-chip-active, .cb-chip-success { background: var(--success-50, #ecfdf5); color: var(--success-700, #047857); }
    .cb-chip-closed, .cb-chip-danger { background: var(--danger-50, #fef2f2); color: var(--danger-700, #b91c1c); }
    .cb-section { padding: 1.25rem 1.5rem; border-top: 1px solid var(--gray-200); }
    .dark .cb-section { border-color: rgb(255 255 255 / .08); }
    .cb-section-title { font-size: .8125rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--gray-500); margin-bottom: .75rem; }
    .cb-list { display: grid; gap: .625rem; font-size: .875rem; color: var(--gray-700); }
    .dark .cb-list { color: var(--gray-200); }
    .cb-list li { display: flex; gap: .625rem; align-items: flex-start; overflow-wrap: anywhere; }
    .cb-icon { flex: none; width: 1.125rem; height: 1.125rem; margin-top: .0625rem; color: var(--gray-400); }
    .cb-stats { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; margin-bottom: .875rem; }
    .cb-stat { border: 1px solid var(--gray-200); border-radius: .5rem; padding: .625rem .75rem; }
    .dark .cb-stat { border-color: rgb(255 255 255 / .08); }
    .cb-stat-value { font-size: 1.25rem; font-weight: 600; color: var(--gray-950); }
    .dark .cb-stat-value { color: #fff; }
    .cb-stat-label { font-size: .75rem; color: var(--gray-500); }
    .cb-kv { display: flex; justify-content: space-between; gap: 1rem; font-size: .875rem; padding: .25rem 0; }
    .cb-kv-label { color: var(--gray-500); }
    .cb-kv-value { text-align: right; color: var(--gray-900); font-weight: 500; }
    .dark .cb-kv-value { color: var(--gray-100); }
    .cb-muted { color: var(--gray-500); font-weight: 400; }
    .cb-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8125rem; }
    .cb-avatar-icon { width: 1.5rem; height: 1.5rem; }
    .cb-text { font-size: .875rem; line-height: 1.5; color: var(--gray-600); }
    .dark .cb-text { color: var(--gray-300); }
    .cb-chip-default, .cb-chip-info { background: var(--primary-50); color: var(--primary-700); }
    .cb-chip-warning { background: var(--warning-50, #fffbeb); color: var(--warning-700, #b45309); }
    .cb-foot { display: flex; justify-content: space-between; gap: 1rem; font-size: .75rem; color: var(--gray-500); }

    /* Detail pages (services, price books): stacked summary + section cards */
    .cb-summary { background: #fff; border: 1px solid var(--gray-200); border-radius: .75rem; overflow: hidden; }
    .dark .cb-summary { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
    .cb-summary-top { display: flex; gap: 1.25rem; align-items: flex-start; padding: 1.5rem; }
    .cb-summary-icon { flex: none; width: 3rem; height: 3rem; border-radius: .75rem; display: grid; place-items: center;
        background: linear-gradient(135deg, var(--primary-500), var(--primary-700)); color: #fff; box-shadow: 0 6px 16px -6px var(--primary-500); }
    .cb-summary-icon-svg { width: 1.5rem; height: 1.5rem; }
    .cb-summary-body { min-width: 0; flex: 1; }
    .cb-chips-flush { margin-top: 0; }
    .cb-summary-text { margin-top: .625rem; max-width: 72ch; font-size: .9375rem; line-height: 1.6; color: var(--gray-600); }
    .dark .cb-summary-text { color: var(--gray-300); }
    .cb-summary-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); border-top: 1px solid var(--gray-200); }
    .dark .cb-summary-stats { border-color: rgb(255 255 255 / .08); }
    .cb-summary-stat { padding: 1rem 1.5rem; border-right: 1px solid var(--gray-200); }
    .dark .cb-summary-stat { border-color: rgb(255 255 255 / .08); }
    .cb-summary-stat:last-child { border-right: 0; }
    .cb-summary-stat-label { font-size: .75rem; font-weight: 500; text-transform: uppercase; letter-spacing: .04em; color: var(--gray-500); }
    .cb-summary-stat-value { margin-top: .25rem; font-size: 1.5rem; font-weight: 600; line-height: 1.2; color: var(--gray-950); font-variant-numeric: tabular-nums; }
    .dark .cb-summary-stat-value { color: #fff; }
    .cb-summary-stat-hint { margin-top: .125rem; font-size: .75rem; color: var(--gray-500); }
    .cb-summary-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem 1.5rem; padding: 1.25rem 1.5rem;
        border-top: 1px solid var(--gray-200); background: var(--gray-50); }
    .dark .cb-summary-details { border-color: rgb(255 255 255 / .08); background: rgb(255 255 255 / .02); }
    .cb-summary-detail-wide { grid-column: 1 / -1; }
    .cb-summary-detail dt { font-size: .75rem; color: var(--gray-500); }
    .cb-summary-detail dd { margin-top: .25rem; font-size: .875rem; font-weight: 500; color: var(--gray-900); overflow-wrap: anywhere; }
    .dark .cb-summary-detail dd { color: var(--gray-100); }
    .cb-count { display: inline-flex; align-items: center; justify-content: center; min-width: 1.5rem; height: 1.25rem; margin-left: .375rem; padding: 0 .4rem;
        border-radius: 9999px; font-size: .75rem; font-weight: 600; vertical-align: middle; background: var(--gray-100); color: var(--gray-600); }
    .dark .cb-count { background: rgb(255 255 255 / .08); color: var(--gray-300); }
    .cb-detail-section .fi-ta-ctn { box-shadow: none; border: 0; border-radius: 0; }
    .cb-detail-section .fi-section-content { padding: 0; }

    /* Page descriptions under the title */
    .fi-header-subheading { max-width: 90ch; font-size: .875rem; line-height: 1.5; color: var(--gray-500); }

    /* Dashboard: stat values fit on one line */
    .fi-wi-stats-overview-stat-value { font-size: 1.5rem; line-height: 2rem; white-space: nowrap; }

    /* Dashboard: needs attention */
    .cb-attention { display: grid; gap: .25rem; }
    .cb-attention-item { display: flex; align-items: center; gap: .75rem; padding: .625rem .5rem; border-radius: .5rem; }
    .cb-attention-item:hover { background: var(--gray-50); }
    .dark .cb-attention-item:hover { background: rgb(255 255 255 / .04); }
    .cb-attention-icon { flex: none; width: 2rem; height: 2rem; border-radius: .5rem; display: grid; place-items: center; }
    .cb-attention-svg { width: 1.125rem; height: 1.125rem; }
    .cb-attention-text { min-width: 0; flex: 1; display: flex; flex-direction: column; }
    .cb-attention-label { font-size: .875rem; font-weight: 500; color: var(--gray-900); }
    .dark .cb-attention-label { color: var(--gray-100); }
    .cb-attention-hint { font-size: .75rem; color: var(--gray-500); }
    .cb-attention-count { flex: none; min-width: 2rem; padding: .125rem .5rem; border-radius: 9999px; font-size: .8125rem; font-weight: 600; text-align: center; }
    .cb-tone-danger { background: var(--danger-50, #fef2f2); color: var(--danger-600, #dc2626); }
    .cb-tone-warning { background: var(--warning-50, #fffbeb); color: var(--warning-600, #d97706); }
    .cb-tone-info { background: var(--primary-50); color: var(--primary-600); }
    .dark .cb-tone-danger, .dark .cb-tone-warning, .dark .cb-tone-info { background: rgb(255 255 255 / .06); }
    .cb-attention-empty { display: flex; gap: .75rem; align-items: center; padding: 1rem .5rem; font-size: .875rem; color: var(--gray-600); }
    .cb-attention-empty-icon { width: 2rem; height: 2rem; color: var(--success-500, #10b981); }

    /* Roles: permission matrix */
    .cb-matrix-wrap { overflow-x: auto; }
    .cb-matrix { width: 100%; border-collapse: collapse; font-size: .8125rem; }
    .cb-matrix th, .cb-matrix td { padding: .5rem .75rem; border-bottom: 1px solid var(--gray-100); text-align: left; white-space: nowrap; }
    .dark .cb-matrix th, .dark .cb-matrix td { border-color: rgb(255 255 255 / .06); }
    .cb-matrix th { font-weight: 600; color: var(--gray-700); position: sticky; top: 0; background: inherit; }
    .dark .cb-matrix th { color: var(--gray-200); }
    .cb-matrix td:first-child { color: var(--gray-700); font-weight: 500; }
    .dark .cb-matrix td:first-child { color: var(--gray-200); }
    .cb-matrix-cell { text-align: center !important; }
    .cb-matrix-custom { margin-left: .375rem; font-size: .6875rem; font-weight: 500; padding: .0625rem .375rem; border-radius: .25rem; background: var(--primary-50); color: var(--primary-700); }
    .cb-dot-manage { color: var(--success-600, #16a34a); }
    .cb-dot-view { color: var(--primary-500); }
    .cb-dot-none { color: var(--gray-300); }

    /* Help & guide */
    .cb-prose { max-width: 78ch; background: #fff; border: 1px solid var(--gray-200); border-radius: .75rem; padding: 1.75rem 2rem; font-size: .9375rem; line-height: 1.7; color: var(--gray-700); }
    .dark .cb-prose { background: var(--gray-900); border-color: rgb(255 255 255 / .1); color: var(--gray-300); }
    .cb-prose h2 { font-size: 1.25rem; font-weight: 600; color: var(--gray-950); margin: 2rem 0 .75rem; scroll-margin-top: 5rem; }
    .cb-prose h2:first-child { margin-top: 0; }
    .dark .cb-prose h2 { color: #fff; }
    .cb-prose p { margin: .75rem 0; }
    .cb-prose ul, .cb-prose ol { margin: .75rem 0; padding-left: 1.25rem; list-style: disc; }
    .cb-prose ol { list-style: decimal; }
    .cb-prose li { margin: .375rem 0; }
    .cb-prose strong { color: var(--gray-900); font-weight: 600; } .dark .cb-prose strong { color: #fff; }
    .cb-prose code { font-size: .8125rem; background: var(--gray-100); padding: .1rem .35rem; border-radius: .25rem; } .dark .cb-prose code { background: rgb(255 255 255 / .08); }
    .cb-prose table { width: 100%; border-collapse: collapse; font-size: .875rem; margin: 1rem 0; }
    .cb-prose th, .cb-prose td { border-bottom: 1px solid var(--gray-200); padding: .5rem .5rem; text-align: left; vertical-align: top; }
    .dark .cb-prose th, .dark .cb-prose td { border-color: rgb(255 255 255 / .08); }

    /* Guided setup */
    .cb-setup-done { display: inline-block; font-weight: 600; color: var(--success-700, #047857); background: var(--success-50, #ecfdf5); padding: .125rem .5rem; border-radius: .375rem; margin-right: .375rem; }
    .cb-setup-list { display: grid; gap: .25rem; }
    .cb-setup-item { display: flex; gap: .75rem; align-items: flex-start; padding: .5rem .25rem; font-size: .875rem; }
    .cb-setup-check { flex: none; width: 1.25rem; height: 1.25rem; border-radius: 9999px; display: grid; place-items: center; font-size: .75rem; border: 1px solid var(--gray-300); color: transparent; }
    .cb-setup-item.done .cb-setup-check { background: var(--success-500, #10b981); border-color: transparent; color: #fff; }
    .cb-setup-item.done .cb-setup-title { color: var(--gray-500); text-decoration: line-through; }
    .cb-setup-title { font-weight: 500; color: var(--gray-900); } .dark .cb-setup-title { color: var(--gray-100); }
    .cb-setup-hint { display: block; font-size: .75rem; color: var(--gray-500); }
    .cb-progress { height: .5rem; border-radius: 9999px; background: var(--gray-100); overflow: hidden; margin: .25rem 0 1rem; }
    .dark .cb-progress { background: rgb(255 255 255 / .08); }
    .cb-progress > span { display: block; height: 100%; background: var(--primary-500); border-radius: inherit; }

    /* Get started */
    .cb-gs { position: relative; }
    .cb-gs-hero { text-align: center; color: #fff; background: var(--primary-600); border-radius: 1rem; padding: 2.5rem 1.5rem 7rem; }
    .cb-gs-hero h1 { font-size: 1.75rem; font-weight: 600; }
    .cb-gs-hero p { margin-top: .375rem; opacity: .9; }
    .cb-gs-card { position: relative; max-width: 52rem; margin: -5rem auto 0; background: #fff; border-radius: .875rem; box-shadow: 0 20px 40px -12px rgb(0 0 0 / .18); border: 1px solid var(--gray-200); overflow: hidden; }
    .dark .cb-gs-card { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
    .cb-gs-progress { display: flex; align-items: center; gap: 1rem; padding: 1rem 1.5rem; border-bottom: 1px solid var(--gray-100); font-size: .875rem; color: var(--gray-600); }
    .dark .cb-gs-progress { border-color: rgb(255 255 255 / .06); color: var(--gray-300); }
    .cb-gs-progress .cb-progress { flex: 1; margin: 0; }
    .cb-gs-row { display: flex; width: 100%; align-items: center; gap: 1.25rem; padding: 1.125rem 1.5rem; text-align: left; border-bottom: 1px solid var(--gray-100); transition: background .15s; cursor: pointer; }
    .dark .cb-gs-row { border-color: rgb(255 255 255 / .06); }
    .cb-gs-row:last-child { border-bottom: 0; }
    .cb-gs-row:hover { background: var(--gray-50); } .dark .cb-gs-row:hover { background: rgb(255 255 255 / .03); }
    .cb-gs-icon { flex: none; display: grid; place-items: center; width: 2.75rem; height: 2.75rem; border-radius: 999px; border: 1px solid var(--gray-200); color: var(--gray-700); }
    .cb-gs-icon svg { width: 1.25rem; height: 1.25rem; }
    .dark .cb-gs-icon { border-color: rgb(255 255 255 / .12); color: var(--gray-200); }
    .cb-gs-text { flex: 1; min-width: 0; }
    .cb-gs-title { display: block; font-weight: 600; color: var(--gray-900); } .dark .cb-gs-title { color: #fff; }
    .cb-gs-desc { display: block; margin-top: .125rem; font-size: .875rem; color: var(--gray-500); }
    .cb-gs-row.is-done .cb-gs-title { color: var(--gray-500); }
    .cb-gs-state { flex: none; display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border-radius: 999px; }
    .cb-gs-row.is-done .cb-gs-state { background: var(--success-500, #10b981); color: #fff; }
    .cb-gs-row:not(.is-done) .cb-gs-state { color: var(--gray-400); }
    .cb-gs-row:not(.is-done):hover .cb-gs-state { background: var(--gray-100); color: var(--gray-700); }
    .cb-gs-check, .cb-gs-chevron { width: 1.125rem; height: 1.125rem; }
    .cb-gs-foot { text-align: center; margin-top: 1.75rem; font-size: .875rem; color: var(--gray-500); }
    .cb-gs-foot a { color: var(--primary-600); text-decoration: underline; font-weight: 500; }
    .cb-gs-foot p { margin-top: .75rem; font-size: .8125rem; }

    /* Installer */
    .cb-install-note { font-size: .875rem; color: var(--gray-500); margin-bottom: .75rem; }
    .cb-install-checks ul { display: grid; gap: .125rem; border: 1px solid var(--gray-200); border-radius: .75rem; padding: .25rem .75rem; }
    .dark .cb-install-checks ul { border-color: rgb(255 255 255 / .1); }
    .cb-install-check { display: flex; gap: .75rem; align-items: flex-start; padding: .5rem 0; border-bottom: 1px solid var(--gray-100); font-size: .875rem; }
    .dark .cb-install-check { border-color: rgb(255 255 255 / .06); }
    .cb-install-check:last-child { border-bottom: 0; }
    .cb-install-icon { flex: none; width: 1.25rem; height: 1.25rem; margin-top: .0625rem; }
    .cb-install-ok .cb-install-icon { color: var(--success-500, #10b981); } .cb-install-warn .cb-install-icon { color: var(--warning-500, #f59e0b); } .cb-install-fail .cb-install-icon { color: var(--danger-500, #ef4444); }
    .cb-install-name { display: block; font-weight: 500; color: var(--gray-900); } .dark .cb-install-name { color: var(--gray-100); }
    .cb-install-fix { display: block; font-size: .75rem; color: var(--gray-500); }
    .cb-install-blocking { margin-top: .75rem; font-size: .875rem; color: var(--danger-600, #dc2626); }
    .cb-install-done { display: grid; gap: 1rem; justify-items: center; text-align: center; padding: 1rem 0; }
    .cb-install-done-icon { width: 3.5rem; height: 3.5rem; color: var(--success-500, #10b981); }
    .cb-install-done p { max-width: 42rem; color: var(--gray-600); } .dark .cb-install-done p { color: var(--gray-300); }
    .cb-install-env { text-align: left; width: 100%; border: 1px solid var(--gray-200); border-radius: .75rem; padding: 1rem; font-size: .875rem; }
    .cb-install-env pre { margin-top: .5rem; background: var(--gray-50); padding: .75rem; border-radius: .5rem; font-size: .8125rem; overflow-x: auto; }
    .dark .cb-install-env pre { background: rgb(255 255 255 / .05); }
    /* Settings */
    .cb-settings-hero { background: #fff; border: 1px solid var(--gray-200); border-radius: 1rem; padding: 1.5rem; display: grid; gap: 1.25rem; margin-bottom: 1.5rem; }
    .dark .cb-settings-hero { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
    .cb-settings-hero-text { display: flex; gap: 1rem; align-items: flex-start; }
    .cb-settings-hero-icon { flex: none; display: grid; place-items: center; width: 3rem; height: 3rem; border-radius: .875rem; color: var(--primary-700); background: var(--primary-100); }
    .dark .cb-settings-hero-icon { color: var(--primary-200); background: color-mix(in oklab, var(--primary-500) 25%, transparent); }
    .cb-settings-hero-icon svg { width: 1.5rem; height: 1.5rem; }
    .cb-settings-hero h1 { font-size: 1.5rem; font-weight: 600; color: var(--gray-950); } .dark .cb-settings-hero h1 { color: #fff; }
    .cb-settings-hero p { margin-top: .25rem; max-width: 48rem; font-size: .875rem; color: var(--gray-500); }
    .cb-settings-stats { display: flex; gap: .75rem; flex-wrap: wrap; }
    .cb-settings-stat { display: flex; align-items: baseline; gap: .375rem; padding: .5rem .875rem; border-radius: .625rem; background: var(--gray-50); font-size: .875rem; color: var(--gray-600); }
    .dark .cb-settings-stat { background: rgb(255 255 255 / .05); color: var(--gray-300); }
    .cb-settings-stat strong { font-size: 1.125rem; color: var(--gray-950); } .dark .cb-settings-stat strong { color: #fff; }
    .cb-settings-stat.is-changed { background: var(--warning-50, #fffbeb); color: var(--warning-700, #b45309); }
    .dark .cb-settings-stat.is-changed { background: color-mix(in oklab, var(--warning-500) 15%, transparent); color: var(--warning-300, #fcd34d); }
    .cb-settings-stat.is-changed strong { color: inherit; }
    .cb-settings-nav { display: flex; flex-wrap: wrap; gap: .5rem; padding-top: 1rem; border-top: 1px solid var(--gray-100); }
    .dark .cb-settings-nav { border-color: rgb(255 255 255 / .06); }
    .cb-settings-nav a { display: inline-flex; align-items: center; gap: .375rem; padding: .375rem .75rem; border-radius: 999px; border: 1px solid var(--gray-200); font-size: .8125rem; font-weight: 500; color: var(--gray-700); transition: background .15s, border-color .15s; }
    .cb-settings-nav a:hover { background: var(--primary-50); border-color: var(--primary-200); color: var(--primary-700); }
    .dark .cb-settings-nav a { border-color: rgb(255 255 255 / .12); color: var(--gray-200); }
    .dark .cb-settings-nav a:hover { background: rgb(255 255 255 / .05); color: #fff; }
    .cb-settings-nav svg { width: 1rem; height: 1rem; }
    .cb-settings-readonly { display: flex; align-items: center; gap: .5rem; font-size: .8125rem; color: var(--gray-600); background: var(--gray-50); border-radius: .625rem; padding: .625rem .875rem; }
    .dark .cb-settings-readonly { background: rgb(255 255 255 / .05); color: var(--gray-300); }
    .cb-settings-readonly svg { width: 1rem; height: 1rem; flex: none; }
    .cb-settings-section { scroll-margin-top: 5rem; }
    .cb-settings-section .fi-fo-field { padding-bottom: 1.25rem; border-bottom: 1px solid var(--gray-100); }
    .dark .cb-settings-section .fi-fo-field { border-color: rgb(255 255 255 / .06); }
    .cb-settings-section .fi-fo-field:last-child { padding-bottom: 0; border-bottom: 0; }
    .cb-setting-help { display: grid; gap: .375rem; max-width: 52rem; }
    .cb-setting-meaning { color: var(--gray-600); } .dark .cb-setting-meaning { color: var(--gray-300); }
    .cb-setting-use { font-size: .8125rem; color: var(--gray-500); padding-left: .625rem; border-left: 2px solid var(--primary-300); }
    .cb-setting-use strong { color: var(--gray-700); font-weight: 600; } .dark .cb-setting-use strong { color: var(--gray-200); }
    .cb-setting-example { font-size: .75rem; color: var(--gray-500); font-style: italic; }
    /* Template variables */
    .cb-vars { border: 1px solid var(--gray-200); border-radius: .75rem; padding: .875rem 1rem; background: var(--gray-50); font-size: .8125rem; }
    .dark .cb-vars { border-color: rgb(255 255 255 / .1); background: rgb(255 255 255 / .03); }
    .cb-vars-head { display: flex; gap: .625rem; align-items: flex-start; margin-bottom: .5rem; }
    .cb-vars-head strong { display: block; color: var(--gray-900); } .dark .cb-vars-head strong { color: #fff; }
    .cb-vars-head span { color: var(--gray-500); }
    .cb-vars-icon { width: 1.25rem; height: 1.25rem; flex: none; color: var(--primary-600); margin-top: .125rem; }
    .cb-vars-group { border-top: 1px solid var(--gray-200); padding: .5rem 0 .25rem; }
    .dark .cb-vars-group { border-color: rgb(255 255 255 / .08); }
    .cb-vars-group summary { cursor: pointer; font-weight: 600; color: var(--gray-700); } .dark .cb-vars-group summary { color: var(--gray-200); }
    .cb-vars-group summary em { font-weight: 400; font-style: normal; color: var(--gray-500); margin-left: .375rem; }
    .cb-vars-group table { width: 100%; margin-top: .375rem; border-collapse: collapse; }
    .cb-vars-group td { padding: .25rem .5rem .25rem 0; vertical-align: top; color: var(--gray-600); } .dark .cb-vars-group td { color: var(--gray-300); }
    .cb-vars-group code { cursor: copy; white-space: nowrap; font-size: .75rem; background: var(--primary-50); color: var(--primary-700); padding: .1rem .375rem; border-radius: .25rem; }
    .dark .cb-vars-group code { background: rgb(255 255 255 / .08); color: var(--primary-300); }
    .cb-vars-group code[data-copied]::after { content: ' ✓ copied'; color: var(--success-600, #16a34a); }
    .cb-vars-example { color: var(--gray-400) !important; white-space: nowrap; }

    /* ---- The portal's own: colours (the dark green menu) and dashboard bits. ---- */
    /* Admin look (docs/ADMIN_PLAN.md, canvas option B with A's menu): Filament's own layout, the portal's dark green menu. */
    .fi-body { background: #f3f5f4; }
    .dark .fi-body { background: var(--gray-950); }
    .fi-sidebar.fi-main-sidebar { background: #0f3d38; color: #cfe5df; }
    @media (min-width: 1024px) { .fi-sidebar.fi-main-sidebar { background: #0f3d38; } }
    .fi-sidebar .fi-sidebar-header { background: transparent; box-shadow: none; border: 0; }
    .fi-sidebar .fi-logo { color: #fff; }
    .fi-sidebar .fi-sidebar-group-label { color: #8fbcb2; }
    .fi-sidebar .fi-sidebar-group-btn .fi-icon,
    .fi-sidebar .fi-sidebar-group-collapse-btn .fi-icon { color: #8fbcb2; }
    .fi-sidebar .fi-sidebar-item-btn { color: #cfe5df; }
    .fi-sidebar .fi-sidebar-item-label { color: #cfe5df; font-weight: 500; }
    .fi-sidebar .fi-sidebar-item-icon { color: #8fbcb2; }
    .fi-sidebar .fi-sidebar-item-btn:hover,
    .fi-sidebar .fi-sidebar-item-btn:focus-visible,
    .fi-sidebar .fi-sidebar-group-dropdown-trigger-btn:hover { background: rgb(255 255 255 / .07); }
    .fi-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: #1d5a53; }
    .fi-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-label,
    .fi-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-icon { color: #fff; }
    .fi-sidebar .fi-sidebar-item-grouped-border-part { background: rgb(255 255 255 / .15); }
    .fi-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-grouped-border-part { background: #5fd4bd; }
    .fi-sidebar .fi-sidebar-footer, .fi-sidebar .fi-user-menu-trigger,
    .fi-sidebar .fi-sidebar-database-notifications-btn { color: #cfe5df; }
    .fi-sidebar .fi-sidebar-database-notifications-btn-label,
    .fi-sidebar .fi-user-menu-trigger .fi-user-name, .fi-sidebar .fi-user-menu-trigger span { color: #cfe5df; }
    .fi-sidebar .fi-sidebar-database-notifications-btn:hover, .fi-sidebar .fi-user-menu-trigger:hover { background: rgb(255 255 255 / .07); }
    .fi-sidebar .fi-icon-btn, .fi-sidebar .fi-sidebar-close-collapse-sidebar-btn, .fi-sidebar .fi-sidebar-open-collapse-sidebar-btn { color: #cfe5df; }
    .fi-sidebar .fi-icon-btn:hover { background: rgb(255 255 255 / .07); }

    /* Dashboard: the work-queue rows and the small "at a glance" cards. */
    .pa-rows { display: grid; }
    .pa-row { display: flex; gap: .75rem; align-items: center; padding: .625rem 0; border-top: 1px solid var(--gray-100); font-size: .875rem; }
    .dark .pa-row { border-color: rgb(255 255 255 / .06); }
    .pa-row:first-child { border-top: 0; }
    .pa-row-main { flex: 1; min-width: 0; }
    .pa-row-title { font-weight: 600; color: var(--gray-950); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dark .pa-row-title { color: #fff; }
    .pa-row-sub { font-size: .8125rem; color: var(--gray-500); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .pa-row-when { font-size: .8125rem; color: var(--gray-500); white-space: nowrap; }
    .pa-kv { display: flex; gap: .75rem; padding: .5rem 0; border-top: 1px solid var(--gray-100); font-size: .875rem; }
    .dark .pa-kv { border-color: rgb(255 255 255 / .06); }
    .pa-kv:first-child { border-top: 0; }
    .pa-kv-label { flex: 1; color: var(--gray-700); }
    .dark .pa-kv-label { color: var(--gray-300); }
    .pa-kv-value { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--gray-950); }
    .dark .pa-kv-value { color: #fff; }
    .pa-dot { width: .5625rem; height: .5625rem; border-radius: 9999px; flex: none; }
    .pa-empty { font-size: .875rem; color: var(--gray-500); padding: .5rem 0; }
    .pa-note { font-size: .75rem; color: var(--gray-500); margin-top: .5rem; }

    /* Tabs: the customer portal's pill style (frontend SectionTabs): a light green pill for the chosen one in a rounded box. */
    .fi-tabs { gap: .25rem; }
    .fi-tabs:not(.fi-contained), .fi-tabs.fi-contained { width: fit-content; max-width: 100%; margin-inline: 0; padding: .25rem; border-radius: 1rem;
        background: #fff; box-shadow: none; border: 1px solid var(--gray-200); }
    .dark .fi-tabs:not(.fi-contained), .dark .fi-tabs.fi-contained { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
    .fi-tabs-item { border-radius: .75rem; padding: .5rem .875rem; font-weight: 600; }
    .fi-tabs-item .fi-tabs-item-label { color: var(--gray-500); font-weight: 600; }
    .fi-tabs-item.fi-active { background: #e6f2ef; }
    .fi-tabs-item.fi-active .fi-tabs-item-label, .fi-tabs-item.fi-active > .fi-icon { color: #0d6b62; }
    .dark .fi-tabs-item.fi-active { background: rgb(95 212 189 / .15); }
    .dark .fi-tabs-item.fi-active .fi-tabs-item-label { color: #5fd4bd; }
    .fi-sc-tabs.fi-contained > .fi-tabs { margin: .75rem .75rem 0; }

    /* Dashboard: widgets in one row stretch to the same height (no ragged gaps). */
    .fi-wi > .fi-grid-col, .fi-wi-widget { height: 100%; }
    .fi-wi-widget > .fi-section { height: 100%; }

    /* Forms: a chosen option stays on one line ("…" when long), so fields side by side keep the same height. */
    .fi-select-input .fi-select-input-value-ctn > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; overflow-wrap: normal; word-break: normal; display: block; }
    .fi-select-input .fi-select-input-value-ctn { min-width: 0; }

    /* Record pages: top-level tabs sit apart from the summary, and the cards inside a tab are spaced like page sections. */
    .fi-sc-tabs:not(.fi-contained) { margin-top: .5rem; }
    .fi-sc-tabs:not(.fi-contained) > .fi-sc-tabs-tab.fi-active { margin-top: 1rem; display: grid; gap: 1.25rem; }

    {{-- Menu items with sub-items (Compute plans › Plan categories, Operating systems › OS versions, Help guides › Help
         topics): a chevron, turned down while the section is open. A Blade comment: not sent to the browser. --}}
    .fi-sidebar-item > a:is([href$="/admin/catalog/sizes"], [href$="/admin/catalog/operating-systems"], [href$="/admin/support/help-articles"])::after {
        content: ""; margin-inline-start: auto; width: .875rem; height: .875rem; flex-shrink: 0; opacity: .7; background: currentColor;
        -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath d='M7.2 4.2a.75.75 0 0 1 1.06 0l5.25 5.25a.75.75 0 0 1 0 1.06l-5.25 5.25a.75.75 0 1 1-1.06-1.06L11.92 10 7.2 5.28a.75.75 0 0 1 0-1.06Z'/%3E%3C/svg%3E") center / contain no-repeat;
                mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath d='M7.2 4.2a.75.75 0 0 1 1.06 0l5.25 5.25a.75.75 0 0 1 0 1.06l-5.25 5.25a.75.75 0 1 1-1.06-1.06L11.92 10 7.2 5.28a.75.75 0 0 1 0-1.06Z'/%3E%3C/svg%3E") center / contain no-repeat;
        transition: transform .15s ease;
    }
    .fi-sidebar-item:is(.fi-active, .fi-sidebar-item-has-active-child-items) > a::after { transform: rotate(90deg); }

    /* Dashboard: cards in a row are as tall as the tallest, headers one line high, totals as a quiet pill. */
    .fi-wi-widget > .fi-section { height: 100%; }
    .fi-wi-widget > .fi-section > .fi-section-header { min-height: 3.5rem; align-items: center; }
    .cb-attention-total { border-radius: 999px; padding: .125rem .625rem; font-size: .8125rem; font-weight: 600; background: var(--gray-100); color: var(--gray-700); }
    .dark .cb-attention-total { background: var(--gray-800); color: var(--gray-200); }
</style>
