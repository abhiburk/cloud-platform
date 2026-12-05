{{-- The admin's search modal (App\Livewire\CommandPalette); opened by the top bar's Search button or ⌘K / Ctrl K. --}}
<div
    x-data="{
        active: 0,
        items() { return [...document.querySelectorAll('#cp-results [data-cp-item]')] },
        open() { $dispatch('open-modal', { id: 'command-palette' }); setTimeout(() => document.getElementById('cp-q')?.focus(), 80) },
        move(step) {
            const items = this.items();
            if (items.length === 0) return;
            this.active = (this.active + step + items.length) % items.length;
            items[this.active].scrollIntoView({ block: 'nearest' });
        },
        go() { this.items()[this.active]?.click() },
    }"
    x-on:keydown.meta.k.window.prevent="open()"
    x-on:keydown.ctrl.k.window.prevent="open()"
    x-on:open-command-palette.window="open()"
>
    <x-filament::modal id="command-palette" width="2xl" :close-button="false" class="cp-modal">
        <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
            <x-filament::input
                id="cp-q"
                type="search"
                autocomplete="off"
                placeholder="Search organizations, machines, tickets, invoices, pages…"
                wire:model.live.debounce.250ms="query"
                x-on:input="active = 0"
                x-on:keydown.down.prevent="move(1)"
                x-on:keydown.up.prevent="move(-1)"
                x-on:keydown.enter.prevent="go()"
            />
        </x-filament::input.wrapper>

        <div id="cp-results" class="cp-results" wire:loading.class="cp-loading" wire:target="query">
            @php($i = 0)
            @forelse ($groups as $label => $items)
                <div class="cp-group">{{ $label }}</div>
                @foreach ($items as $item)
                    <a href="{{ $item['url'] }}" data-cp-item class="cp-item"
                       x-bind:class="active === {{ $i }} && 'cp-active'" x-on:mouseenter="active = {{ $i }}">
                        <span class="cp-title">{{ $item['title'] }}</span>
                        @if ($item['details'] !== '')
                            <span class="cp-details">{{ $item['details'] }}</span>
                        @endif
                    </a>
                    @php($i++)
                @endforeach
            @empty
                <p class="cp-empty">Nothing found for “{{ $query }}”.</p>
            @endforelse
        </div>

        <div class="cp-hints"><span><kbd>↑</kbd><kbd>↓</kbd> move</span><span><kbd>↵</kbd> open</span><span><kbd>esc</kbd> close</span></div>
    </x-filament::modal>
</div>
