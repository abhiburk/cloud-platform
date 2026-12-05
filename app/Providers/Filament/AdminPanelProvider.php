<?php

namespace App\Providers\Filament;

use App\Filament\Support\CloudBillLinks;
use App\Http\Controllers\Admin\OpenCloudBillController;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Toggle;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Site\Domain\Brand;
use Modules\Support\Http\Controllers\TicketController;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // As in CloudBill's admin: forms open as a full-height panel from the right; plain confirmations stay dialogs.
        Action::configureUsing(static function (Action $action): void {
            $hasForm = static fn (Action $action): bool => (fn (): bool => $this->schema !== null)->call($action);
            $action->slideOver($hasForm)->modalWidth(static fn (Action $action): ?string => $hasForm($action) ? '2xl' : null);
        });
        // Forms: on/off switches, ticks and uploads take a whole row (no empty space beside or under them).
        Toggle::configureUsing(static fn (Toggle $field) => $field->columnSpanFull());
        Checkbox::configureUsing(static fn (Checkbox $field) => $field->columnSpanFull());
        FileUpload::configureUsing(static fn (FileUpload $field) => $field->columnSpanFull());
        // Create and edit always carry a form, set later from the resource: always the side panel.
        CreateAction::configureUsing(static fn (CreateAction $action) => $action->slideOver()->modalWidth('2xl'));
        EditAction::configureUsing(static fn (EditAction $action) => $action->slideOver()->modalWidth('2xl'));
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->authGuard('staff')
            ->authPasswordBroker('staff')
            ->login()
            ->passwordReset()
            // The admin follows Branding (docs/PLATFORM_SETTINGS_PLAN.md §8): "{name} admin", its logos and tab icon.
            ->brandName(static fn (): string => self::brand()?->name.' admin')
            ->brandLogo(static fn (): ?string => ($p = self::brand()?->logo_path) === null ? null : Storage::disk('public')->url($p))
            ->darkModeBrandLogo(static function (): ?string {
                $brand = self::brand();
                $path = $brand === null ? null : ($brand->logo_dark_path ?? $brand->logo_path);

                return $path === null ? null : Storage::disk('public')->url($path);
            })
            ->brandLogoHeight('2rem')
            ->favicon(static fn (): ?string => ($p = self::brand()?->favicon_path) === null ? null : Storage::disk('public')->url($p))
            ->colors(['primary' => Color::Teal])
            ->font('IBM Plex Sans')
            // Canvas option B with option A's menu: Filament's layout and top bar (notifications, profile), the portal's dark green sidebar.
            ->sidebarCollapsibleOnDesktop()
            ->renderHook(PanelsRenderHook::HEAD_END, static fn (): string => view('filament.admin-styles')->render())
            // Search: a top-bar button (and ⌘K / Ctrl K) opens a modal with suggestions (App\Livewire\CommandPalette).
            // Filament's own field stays off (it appears by itself when a resource has a title attribute).
            ->globalSearch(false)
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, static fn (): string => view('filament.command-palette-trigger')->render())
            ->renderHook(PanelsRenderHook::BODY_END, static fn (): string => Filament::auth()->check() ? Blade::render('@livewire(\App\Livewire\CommandPalette::class)') : '')
            // The bell: staff alerts (cloud health and others; docs/ADMIN_PLAN.md §7.7).
            ->databaseNotifications()->databaseNotificationsPolling('60s')
            // Top-bar search: organizations, machines (name or IP), tickets, invoices (docs/ADMIN_PLAN.md §7.8).
            ->navigationGroups([
                // Daily work first; what is sold, then where it runs; billing and settings last.
                NavigationGroup::make('Customers'),
                NavigationGroup::make('Orders'),
                NavigationGroup::make('Support'),
                NavigationGroup::make('Products'),
                NavigationGroup::make('Services & pricing'),
                NavigationGroup::make('Infrastructure'),
                NavigationGroup::make('Billing'),
                NavigationGroup::make('Settings')->collapsed(),
            ])
            ->navigationItems([
                // Deep links and one-time sign-in come with A3 (docs/ADMIN_PLAN.md §6).
                NavigationItem::make('Open CloudBill')->group('Billing')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(static fn (): string => CloudBillLinks::home(), shouldOpenInNewTab: true)
                    ->visible(static fn (): bool => auth('staff')->user()?->role->sees('Billing') ?? false),
            ])
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()], isRequired: static fn (): bool => config()->boolean('platform.admin.mfa_required'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            // A ticket's files for staff (docs/SUPPORT.md): behind the panel's own sign-in, two-factor included.
            ->authenticatedRoutes(function (): void {
                Route::get('support-files/{attachment}', [TicketController::class, 'staffAttachment'])->whereUuid('attachment')->name('support.attachment');
                // Opens a CloudBill page signed in as the same staff member (CloudBill ADR-0063).
                Route::get('cloudbill', OpenCloudBillController::class)->name('cloudbill');
            });
    }

    /** Branding, if there is one yet (a fresh install before seeding has none). */
    private static function brand(): ?Brand
    {
        try {
            return Brand::query()->where('is_default', true)->first();
        } catch (\Throwable) {
            return null;
        }
    }
}
