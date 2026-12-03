<style>
    /* Admin look (docs/ADMIN_PLAN.md, canvas option B with A's menu): Filament's own layout, the portal's dark green menu. */
    .fi-body { background: #f3f5f4; }
    .dark .fi-body { background: var(--gray-950); }
    .fi-sidebar.fi-main-sidebar { background: #0f3d38; color: #cfe5df; }
    @media (min-width: 1024px) { .fi-sidebar.fi-main-sidebar { background: #0f3d38; } }
    .fi-sidebar .fi-sidebar-header { background: transparent; box-shadow: none; border: 0; }
    .fi-sidebar .fi-logo { color: #fff; }
    .fi-sidebar .fi-sidebar-group-label { color: #8fbcb2; font-size: .71875rem; letter-spacing: .06em; text-transform: uppercase; font-weight: 600; }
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
</style>
