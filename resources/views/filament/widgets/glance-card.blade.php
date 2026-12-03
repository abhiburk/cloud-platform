<x-filament-widgets::widget>
    <x-filament::section :heading="$heading" :description="$description" :icon="$icon ?? null" compact>
        @if ($link)
            <x-slot name="afterHeader"><x-filament::link :href="$link['url']" size="sm" :target="$link['external'] ? '_blank' : null">{{ $link['label'] }}</x-filament::link></x-slot>
        @endif
        <div>
            @forelse ($rows as $row)
                <div class="pa-kv">
                    @isset($row['dot'])<span class="pa-dot" style="margin-top: .375rem; background: {{ $row['dot'] }}" aria-hidden="true"></span>@endisset
                    <span class="pa-kv-label">{{ $row['label'] }}@isset($row['hint'])<span class="pa-row-sub" style="display: block">{{ $row['hint'] }}</span>@endisset</span>
                    @if (! empty($row['url']))
                        <x-filament::link :href="$row['url']" class="pa-kv-value" :target="($row['external'] ?? false) ? '_blank' : null">{{ $row['value'] }}</x-filament::link>
                    @else
                        <span class="pa-kv-value">{{ $row['value'] }}</span>
                    @endif
                </div>
            @empty
                <p class="pa-empty">{{ $empty ?? 'Nothing yet.' }}</p>
            @endforelse
        </div>
        @if ($note)<p class="pa-note">{{ $note }}</p>@endif
    </x-filament::section>
</x-filament-widgets::widget>
