<x-filament-widgets::widget>
    @php($items = $this->items())
    <x-filament::section :icon="$this->icon()" :heading="$this->heading()" compact>
        {{-- One header line on every card; the total waiting on the right, the explanation as its tooltip. --}}
        <x-slot name="afterHeader"><span class="cb-attention-total" title="{{ $this->description() }}">{{ array_sum(array_column($items, 'count')) ?: 'None' }}</span></x-slot>
        @if ($items === [])
            <div class="cb-attention-empty">
                <x-filament::icon icon="heroicon-o-check-badge" class="cb-attention-empty-icon" />
                <div><strong>All clear.</strong> {{ $this->allClear() }}</div>
            </div>
        @else
            <ul class="cb-attention">
                @foreach ($items as $item)
                    <li>
                        <a href="{{ $item['url'] }}" class="cb-attention-item">
                            <span class="cb-attention-icon cb-tone-{{ $item['tone'] }}"><x-filament::icon :icon="$item['icon']" class="cb-attention-svg" /></span>
                            <span class="cb-attention-text"><span class="cb-attention-label">{{ $item['label'] }}</span><span class="cb-attention-hint">{{ $item['hint'] }}</span></span>
                            <span class="cb-attention-count cb-tone-{{ $item['tone'] }}">{{ $item['count'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
