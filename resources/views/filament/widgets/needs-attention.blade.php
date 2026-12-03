<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-bell-alert" heading="Needs attention" description="Customers and orders waiting for the team, newest data on every load." compact>
        @php($items = $this->items())
        @if ($items === [])
            <div class="cb-attention-empty">
                <x-filament::icon icon="heroicon-o-check-badge" class="cb-attention-empty-icon" />
                <div><strong>All clear.</strong> Nothing is waiting for the team.</div>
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
