@php($open = '{'.'{')
@php($close = '}'.'}')
<div class="cb-vars">
    <div class="cb-vars-head">
        <x-filament::icon icon="heroicon-o-variable" class="cb-vars-icon" />
        <div>
            <strong>Variables you can use</strong>
            <span>In the subject, type them as <code>{{ $open }} variable {{ $close }}</code>. In the text, type <code>{{ $open }}</code> to pick one from a list. Click a variable to copy it. A variable without a value is left out.</span>
        </div>
    </div>
    @foreach ($groups as $group)
        <details class="cb-vars-group" @if ($loop->first) open @endif>
            <summary>{{ $group['title'] }} @if ($group['hint'] !== '')<em>{{ $group['hint'] }}</em>@endif</summary>
            <table>
                @foreach ($group['variables'] as $name => [$meaning, $example])
                    @php($tag = $open.' '.$name.' '.$close)
                    <tr>
                        <td><code x-data x-on:click="navigator.clipboard?.writeText(@js($tag)); $el.dataset.copied = '1'; setTimeout(() => delete $el.dataset.copied, 1200)" title="Click to copy">{{ $tag }}</code></td>
                        <td>{{ $meaning }}</td>
                        <td class="cb-vars-example">{{ $example }}</td>
                    </tr>
                @endforeach
            </table>
        </details>
    @endforeach
</div>
