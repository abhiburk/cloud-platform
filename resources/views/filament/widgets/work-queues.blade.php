<x-filament-widgets::widget>
    <x-filament::section :content-before="true">
        <x-slot name="heading">Needs your attention</x-slot>
        <x-slot name="afterHeader"><x-filament::link :href="$all" size="sm">View all</x-filament::link></x-slot>

        <x-filament::tabs label="Work queues" class="-mt-2 mb-2">
            @foreach ($tabs as $key => [$label, $count])
                <x-filament::tabs.item :active="$queue === $key" wire:click="$set('queue', '{{ $key }}')" :badge="$count ?: null"
                    :badge-color="$key === 'failed' ? 'danger' : 'warning'">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        <div class="pa-rows">
            @forelse ($rows as $row)
                <div class="pa-row">
                    @if ($row['tone'] === 'danger')<span class="pa-dot" style="background: var(--danger-500)" aria-hidden="true"></span>@endif
                    <div class="pa-row-main">
                        <div class="pa-row-title">{{ $row['title'] }}</div>
                        <div class="pa-row-sub">{{ $row['sub'] }}</div>
                    </div>
                    <span class="pa-row-when">{{ $row['when'] }}</span>
                    @if ($row['url'])<x-filament::button tag="a" :href="$row['url']" size="sm" color="gray" outlined>Open</x-filament::button>@endif
                </div>
            @empty
                <p class="pa-empty">Nothing waiting here.</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
