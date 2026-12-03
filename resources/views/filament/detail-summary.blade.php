{{-- Summary card of a DetailRecordPage: icon, chips, description, key figures strip, details grid. --}}
<div class="cb-summary">
    <div class="cb-summary-top">
        <div class="cb-summary-icon"><x-filament::icon :icon="$icon" class="cb-summary-icon-svg" /></div>
        <div class="cb-summary-body">
            <div class="cb-chips cb-chips-flush">
                @foreach ($chips as [$label, $tone])
                    <span class="cb-chip @if ($tone) cb-chip-{{ $tone }} @endif">{{ $label }}</span>
                @endforeach
            </div>
            @if (! empty($description))
                <p class="cb-summary-text">{{ $description }}</p>
            @endif
        </div>
    </div>

    @if (! empty($stats))
        <div class="cb-summary-stats">
            @foreach ($stats as $stat)
                <div class="cb-summary-stat">
                    <div class="cb-summary-stat-label">{{ $stat[1] }}</div>
                    <div class="cb-summary-stat-value">{{ $stat[0] }}</div>
                    @if (! empty($stat[2]))
                        <div class="cb-summary-stat-hint">{{ $stat[2] }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    @if (! empty($details))
        <dl class="cb-summary-details">
            @foreach ($details as [$label, $value])
                <div @class(['cb-summary-detail', 'cb-summary-detail-wide' => is_array($value) && count($value) > 6])>
                    <dt>{{ $label }}</dt>
                    <dd>
                        @if (is_array($value))
                            <span class="cb-tags cb-chips-flush">
                                @forelse ($value as $tag)
                                    <span class="cb-tag">{{ $tag }}</span>
                                @empty
                                    —
                                @endforelse
                            </span>
                        @else
                            {{ $value !== '' ? $value : '—' }}
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @endif
</div>
