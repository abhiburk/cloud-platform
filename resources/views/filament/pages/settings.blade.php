<div class="cb-settings-hero">
    <div class="cb-settings-hero-text">
        <span class="cb-settings-hero-icon"><x-filament::icon icon="heroicon-o-cog-6-tooth" /></span>
        <div>
            <h1>Settings</h1>
            <p>How the portal behaves. Every setting explains what it does and when to change it; anything you have not changed uses the default. Name, logo and the sign-in page's words are in <a href="{{ \App\Filament\Pages\Branding::getUrl() }}" class="underline">Branding</a>; what notifications say in <a href="{{ \App\Filament\Resources\Team\EmailTemplateResource::getUrl() }}" class="underline">Notification templates</a>, how they are delivered in <a href="{{ \App\Filament\Resources\NotificationChannels\NotificationChannelResource::getUrl() }}" class="underline">Notification channels</a>.</p>
        </div>
    </div>
    <div class="cb-settings-stats">
        <div class="cb-settings-stat"><strong>{{ $total }}</strong><span>settings</span></div>
        <div class="cb-settings-stat {{ $changed > 0 ? 'is-changed' : '' }}"><strong>{{ $changed }}</strong><span>changed from default</span></div>
    </div>
    <nav class="cb-settings-nav" aria-label="Setting groups">
        @foreach ($groups as $id => $group)
            <a href="#{{ $id }}" x-on:click.prevent="document.querySelector('[data-settings-group={{ $id }}]')?.scrollIntoView({ behavior: 'smooth', block: 'start' })"><x-filament::icon :icon="$group['icon']" />{{ $group['title'] }}</a>
        @endforeach
    </nav>
</div>
