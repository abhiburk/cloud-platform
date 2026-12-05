{{-- The top bar's search button: opens the search modal (App\Livewire\CommandPalette). --}}
<button type="button" class="cp-trigger" x-data x-on:click="$dispatch('open-command-palette')" aria-label="Search">
    <x-filament::icon icon="heroicon-o-magnifying-glass" class="cp-trigger-icon" />
    <span class="cp-trigger-label">Search…</span>
    <kbd x-text="/Mac|iPhone|iPad/.test(navigator.platform) ? '⌘K' : 'Ctrl K'">⌘K</kbd>
</button>
<style>
    .cp-trigger { display: inline-flex; align-items: center; gap: .5rem; height: 2.25rem; min-width: 15rem; padding: 0 .5rem 0 .75rem; margin-inline-end: .5rem;
        border: 1px solid var(--gray-200); border-radius: .5rem; background: var(--gray-50); color: var(--gray-500); font-size: .875rem; cursor: pointer; }
    .cp-trigger:hover { border-color: var(--gray-300); color: var(--gray-700); }
    .cp-trigger-icon { width: 1rem; height: 1rem; }
    .cp-trigger-label { flex: 1; text-align: start; }
    .cp-trigger kbd, .cp-hints kbd { font: inherit; font-size: .7rem; padding: .05rem .35rem; border: 1px solid var(--gray-200); border-radius: .25rem; background: white; color: var(--gray-500); }
    .dark .cp-trigger { border-color: var(--gray-700); background: var(--gray-900); color: var(--gray-400); }
    .dark .cp-trigger kbd, .dark .cp-hints kbd { border-color: var(--gray-700); background: var(--gray-800); color: var(--gray-400); }
    /* Phones: the search fills the header's free space (label shown; no shortcut to show). */
    @media (max-width: 640px) {
        .fi-topbar-end { flex: 1 1 auto; min-width: 0; }
        .cp-trigger { flex: 1 1 auto; min-width: 0; margin-inline-end: .25rem; }
        .cp-trigger kbd { display: none; }
    }
    .cp-modal .fi-modal-content { gap: .75rem; }
    .cp-results { max-height: 22rem; overflow-y: auto; margin: 0 -.5rem; }
    .cp-loading { opacity: .6; }
    .cp-group { padding: .5rem .75rem .25rem; font-size: .7rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--gray-500); }
    .cp-item { display: flex; flex-direction: column; padding: .5rem .75rem; border-radius: .375rem; color: var(--gray-950); }
    .cp-item.cp-active { background: var(--gray-100); }
    .cp-title { font-size: .875rem; font-weight: 500; }
    .cp-details { font-size: .75rem; color: var(--gray-500); }
    .cp-empty { padding: 1.5rem .75rem; text-align: center; font-size: .875rem; color: var(--gray-500); }
    .cp-hints { display: flex; gap: 1rem; font-size: .75rem; color: var(--gray-500); }
    .dark .cp-item { color: white; }
    .dark .cp-item.cp-active { background: var(--gray-800); }
</style>
