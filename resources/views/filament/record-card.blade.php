{{--
    Generic profile card of a record page (BaseRecordPage::card()):
    initials|icon, title, subtitle, chips [[label, tone]], sections [title, items, stats, kv, tags, text], foot.
--}}
<div class="cb-card">
    <div class="cb-card-head">
        <div class="cb-avatar">
            @if (! empty($icon))
                <x-filament::icon :icon="$icon" class="cb-avatar-icon" />
            @else
                {{ $initials ?? '' }}
            @endif
        </div>
        <div class="cb-head-text">
            <div class="cb-name">{{ $title }}</div>
            @if (! empty($subtitle))
                <div class="cb-sub">{{ $subtitle }}</div>
            @endif
            @if (! empty($chips))
                <div class="cb-chips">
                    @foreach ($chips as [$label, $tone])
                        <span class="cb-chip @if ($tone) cb-chip-{{ $tone }} @endif">{{ $label }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @foreach ($sections ?? [] as $section)
        <section class="cb-section">
            <h3 class="cb-section-title">{{ $section['title'] }}</h3>
            @if (! empty($section['text']))
                <p class="cb-text">{{ $section['text'] }}</p>
            @endif
            @if (! empty($section['items']))
                <ul class="cb-list">
                    @foreach ($section['items'] as [$itemIcon, $itemText])
                        <li><x-filament::icon :icon="$itemIcon" class="cb-icon" /><span>{{ $itemText }}</span></li>
                    @endforeach
                </ul>
            @endif
            @if (! empty($section['stats']))
                <div class="cb-stats">
                    @foreach ($section['stats'] as [$value, $label])
                        <div class="cb-stat"><div class="cb-stat-value">{{ $value }}</div><div class="cb-stat-label">{{ $label }}</div></div>
                    @endforeach
                </div>
            @endif
            @foreach ($section['kv'] ?? [] as [$label, $value])
                <div class="cb-kv">
                    <div class="cb-kv-label">{{ $label }}</div>
                    <div class="cb-kv-value">
                        @foreach ((array) $value as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </div>
                </div>
            @endforeach
            @if (! empty($section['tags']))
                <div class="cb-tags">
                    @foreach ($section['tags'] as $tag)
                        <span class="cb-tag">{{ $tag }}</span>
                    @endforeach
                </div>
            @endif
        </section>
    @endforeach

    @if (! empty($foot))
        <section class="cb-section cb-foot">
            @foreach ($foot as $line)
                <span>{{ $line }}</span>
            @endforeach
        </section>
    @endif
</div>
