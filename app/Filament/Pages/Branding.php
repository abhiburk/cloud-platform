<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Modules\Billing\Application\BillingRequirements;
use Modules\Site\Domain\Brand;
use Throwable;

/**
 * The operator's branding in the portal: name, logo, the sign-in panel's words, support and company details. The
 * look (colours, fonts, layouts) is the theme; this page is the words, so one theme serves any operator or region.
 *
 * @property-read Schema $form
 */
class Branding extends Page
{
    use GatedByRole;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSwatch;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(Brand::current()->toArray());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Identity')->description('What customers see in the browser tab, the menu and emails.')->columns(2)->schema([
                TextInput::make('name')->label('Product name')->required()->maxLength(80),
                Select::make('theme')->options(['workspace' => 'Workspace'])->required()->native(false)
                    ->helperText('The look: colours, fonts and layouts. More themes join the collection later.'),
                Select::make('default_country')->label('Default country at sign-up')->options(fn (): array => self::countries())->searchable()->required()->native(false)
                    ->helperText('Sign-up starts with this country and its mobile code. Customers can still pick any other.'),
                FileUpload::make('logo_path')->label('Logo')->image()->disk('public')->directory('branding')->visibility('public')->maxSize(1024)
                    ->helperText('Square works best (at least 128 × 128). PNG or SVG.'),
                FileUpload::make('logo_dark_path')->label('Logo on dark backgrounds')->image()->disk('public')->directory('branding')->visibility('public')->maxSize(1024)
                    ->helperText('Optional: shown in dark mode. Without it, the logo above is used everywhere.'),
                FileUpload::make('favicon_path')->label('Browser tab icon')->image()->disk('public')->directory('branding')->visibility('public')->maxSize(256),
            ]),
            Section::make('Sign-in panel')->description('The panel beside sign-in and sign-up. Write it for your market: region, tax and data centres.')->columns(2)->schema([
                TextInput::make('headline')->required()->maxLength(160)->columnSpanFull()->placeholder('Servers in Frankfurt, billed by the hour.'),
                Textarea::make('pitch')->rows(2)->maxLength(400)->columnSpanFull(),
                TagsInput::make('highlights')->label('Highlights')->placeholder('Add a short point')->rules(['array', 'max:3'])->nestedRecursiveRules(['string', 'max:40'])
                    ->helperText('Up to 3 short points, e.g. "EU data residency".'),
                TextInput::make('footer_line')->maxLength(160)->placeholder('Hosted in the EU · VAT invoices'),
            ]),
            Section::make('Contact and company')->description('Shown in footers, legal pages and help text.')->columns(2)->schema([
                TextInput::make('support_email')->email()->maxLength(320),
                TextInput::make('account_number_prefix')->label('Account number prefix')->helperText('Customers\' account numbers start with it, e.g. JC-482913. Existing numbers keep theirs.')
                    ->required()->maxLength(6)->regex('/^[A-Za-z]{1,6}$/'),
                TextInput::make('support_phone')->tel()->maxLength(30),
                TextInput::make('company_legal_name')->maxLength(200),
                TextInput::make('company_address')->maxLength(400),
                TextInput::make('website_url')->label('Website')->url()->maxLength(500)->placeholder('https://example.com')
                    ->helperText('Linked from emails and the sign-in page.'),
                TextInput::make('status_page_url')->label('Status page')->url()->maxLength(500)->placeholder('https://status.example.com')
                    ->helperText('Where customers check for outages: linked from the account menu, emails and announcements.'),
            ]),
        ]);
    }

    /** @return array<string, string> code => name: the countries CloudBill can bill (the saved one if CloudBill is unreachable). */
    private static function countries(): array
    {
        try {
            $countries = collect(app(BillingRequirements::class)->get()['countries'])
                ->mapWithKeys(fn (array $c): array => [(string) $c['code'] => (string) $c['name']])->all();
        } catch (Throwable) {
            $countries = [];
        }
        $current = Brand::current()->default_country;

        return $countries === [] ? [$current => $current] : $countries;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save branding')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        /** @var array<string, mixed> $state */
        $state = $this->form->getState();
        Brand::current()->update([...$state, 'highlights' => array_values($state['highlights'] ?? [])]);
        Notification::make()->success()->title('Branding saved')->body('The portal shows it right away.')->send();
    }
}
