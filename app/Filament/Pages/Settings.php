<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\Application\MailSettings;
use Modules\Site\Application\Captcha;
use Modules\Site\Application\Settings as PlatformSettings;
use Modules\Site\Application\SettingsRegistry;
use Modules\Site\Application\SignUpRules;
use Throwable;

/**
 * Platform settings (docs/PLATFORM_SETTINGS_PLAN.md §1), built like CloudBill's Settings page: every setting of the
 * SettingsRegistry by group, each explained in plain words, "Default / Changed" with "Use default", one Save. Admins
 * only (the Settings menu group). Secrets are never shown back; empty keeps the saved one.
 *
 * @property-read Schema $form
 */
class Settings extends Page
{
    use GatedByRole;

    protected static ?string $title = 'Settings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = -1;

    /** @var array<string, mixed> form state; keys use `__` instead of dots */
    public array $data = [];

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill($this->toState(app(PlatformSettings::class)->all()));
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function content(Schema $schema): Schema
    {
        $settings = app(PlatformSettings::class);

        return $schema->components([
            View::make('filament.pages.settings')->viewData(['groups' => SettingsRegistry::GROUPS, 'total' => count(SettingsRegistry::all()), 'changed' => count($settings->changed())]),
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save changes')->submit('save')->icon('heroicon-m-check')])->sticky()]),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (SettingsRegistry::GROUPS as $id => $group) {
            $sections[] = Section::make($group['title'])->description($group['intro'])->icon($group['icon'])
                ->extraAttributes(['data-settings-group' => $id, 'class' => 'cb-settings-section'])
                ->headerActions($this->groupActions($id))
                ->schema(array_map(fn (string $key): Field => $this->field($key), array_keys($group['settings'])));
        }

        return $schema->components($sections)->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = app(PlatformSettings::class);
        $current = $settings->all();
        $state = $this->form->getState();
        $changes = [];
        foreach (array_keys(SettingsRegistry::all()) as $key) {
            $value = $this->fromState($key, $state[self::alias($key)] ?? null);
            if ((SettingsRegistry::find($key)['secret'] ?? false) && $value === '') {
                continue;   // empty: keep the saved secret
            }
            if ($value != $current[$key]) {
                $changes[$key] = $value;
            }
        }
        if ($changes === []) {
            Notification::make()->info()->title('Nothing to save')->body('No setting was changed.')->send();

            return;
        }
        $this->refuseUntestedMail([...$current, ...$changes]);
        try {
            $settings->set($changes, $this->staff());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $m, string $k): array => ['data.'.self::alias($k) => $m])->all());
        }
        $titles = array_map(static fn (string $key): string => SettingsRegistry::find($key)['title'], array_keys($changes));
        Notification::make()->success()->title(count($changes) === 1 ? 'Setting saved' : count($changes).' settings saved')->body(implode(', ', $titles))->send();
        $this->form->fill($this->toState($settings->all()));
    }

    /** @return list<Action> */
    private function groupActions(string $group): array
    {
        return match ($group) {
            'email' => [$this->testEmailAction()],
            'captcha' => [$this->testCaptchaAction()],
            default => [],
        };
    }

    /**
     * The mail server can be switched on (or changed while on) only with details a test email went through.
     *
     * @param  array<string, mixed>  $next
     */
    private function refuseUntestedMail(array $next): void
    {
        if ($next['mail.custom'] !== true) {
            return;
        }
        $s = self::mailDetails($next);
        if ($s['host'] === '') {
            throw ValidationException::withMessages(['data.mail__host' => 'Enter the SMTP server before switching these settings on.']);
        }
        if (! app(MailSettings::class)->tested(MailSettings::fingerprint($s))) {
            throw ValidationException::withMessages(['data.mail__custom' => 'Send a test email with these details first ("Send test email" above), so a typo can\'t stop every email.']);
        }
    }

    /** Checks the chosen provider's secret key (the one in the form, else the saved one) with the provider. */
    private function testCaptchaAction(): Action
    {
        return Action::make('testCaptcha')->label('Test the secret key')->icon('heroicon-m-shield-check')->color('gray')
            ->action(function (): void {
                $provider = (string) ($this->data['captcha__provider'] ?? '');
                if (! isset(Captcha::PROVIDERS[$provider])) {
                    Notification::make()->warning()->title('Choose a provider first')->send();

                    return;
                }
                $secret = trim((string) ($this->data[self::alias("captcha.{$provider}.secret")] ?? ''));
                $secret = $secret !== '' ? $secret : (string) app(PlatformSettings::class)->get("captcha.{$provider}.secret");
                if ($secret === '') {
                    Notification::make()->warning()->title('Enter the secret key first')->send();

                    return;
                }
                $result = Captcha::testSecret($provider, $secret);
                Notification::make()->{$result['ok'] ? 'success' : 'danger'}()->title(Captcha::PROVIDERS[$provider])->body($result['message'])->send();
            });
    }

    private function testEmailAction(): Action
    {
        return Action::make('testEmail')->label('Send test email')->icon('heroicon-m-paper-airplane')->color('gray')
            ->modalDescription('Sends one email through the details in the form now (saved or not). When it arrives, switch on "Use these settings" and save.')
            ->schema([TextInput::make('to')->label('Send to')->email()->required()->default(fn (): string => (string) $this->staff()?->email)])
            ->action(function (array $data): void {
                $saved = app(PlatformSettings::class)->all();
                $form = [];
                foreach (array_keys(SettingsRegistry::GROUPS['email']['settings']) as $key) {
                    $form[$key] = $this->fromState($key, $this->data[self::alias($key)] ?? null);
                }
                if ($form['mail.password'] === '') {
                    $form['mail.password'] = $saved['mail.password'];   // empty in the form: the saved one
                }
                $s = self::mailDetails($form);
                if ($s['host'] === '') {
                    Notification::make()->danger()->title('Enter the SMTP server first')->send();

                    return;
                }
                try {
                    app(MailSettings::class)->sendTest($s, (string) $data['to']);
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('The test email was not sent')->body(mb_substr($e->getMessage(), 0, 400))->persistent()->send();

                    return;
                }
                Notification::make()->success()->title('Test email sent')->body("Check {$data['to']}. If it arrived, switch on \"Use these settings\" and save.")->send();
            });
    }

    /**
     * @param  array<string, mixed>  $values  setting key => value
     * @return array{host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string, reply_to: string}
     */
    private static function mailDetails(array $values): array
    {
        return ['host' => trim((string) $values['mail.host']), 'port' => (int) $values['mail.port'], 'encryption' => (string) $values['mail.encryption'],
            'username' => (string) $values['mail.username'], 'password' => (string) $values['mail.password'], 'from_address' => (string) $values['mail.from_address'],
            'from_name' => (string) $values['mail.from_name'], 'reply_to' => (string) $values['mail.reply_to']];
    }

    private function field(string $key): Field
    {
        $setting = SettingsRegistry::find($key);
        $alias = self::alias($key);
        $default = $setting['default'];
        $secret = $setting['secret'] ?? false;
        $field = match ($setting['control']) {
            'toggle' => Toggle::make($alias)->onIcon('heroicon-m-check')->inline(false),
            'select' => Select::make($alias)->options($setting['options'] ?? [])->selectablePlaceholder(false)->native(false),
            'number' => TextInput::make($alias)->integer()->required()->suffix($setting['suffix'] ?? null),
            'email' => TextInput::make($alias)->email(),
            'tags' => TagsInput::make($alias)->placeholder('Add a domain and press Enter')->reorderable(false)->splitKeys([',', ' ']),
            'countries' => Select::make($alias)->multiple()->searchable()->options(SignUpRules::countries())->placeholder('No countries'),
            'languages' => Select::make($alias)->multiple()->searchable()->options(array_diff_key(SettingsRegistry::LANGUAGES, ['en' => true]))->placeholder('English only'),
            'password' => TextInput::make($alias)->password()->autocomplete('new-password')
                ->placeholder(fn (): string => app(PlatformSettings::class)->get($key) !== '' ? 'Saved · leave empty to keep it' : 'Not set'),
            default => TextInput::make($alias),
        };
        if (isset($setting['when'])) {
            [$on, $is] = $setting['when'];
            $field->visible(fn (Get $get): bool => $get(self::alias($on)) === $is);
        }
        $example = isset($setting['example']) ? '<span class="cb-setting-example">Example: '.e($setting['example']).'</span>' : '';
        $field->label($setting['title'])
            ->helperText(new HtmlString('<span class="cb-setting-help"><span class="cb-setting-meaning">'.e($setting['meaning']).'</span><span class="cb-setting-use"><strong>When to change it:</strong> '.e($setting['use']).'</span>'.$example.'</span>'));
        if ($secret) {
            return $field->hint(fn (): string => app(PlatformSettings::class)->get($key) !== '' ? 'Set' : 'Not set')->hintColor('gray');
        }

        return $field
            ->hint(fn (mixed $state): string => $this->fromState($key, $state) == $default ? 'Default' : 'Changed · default: '.self::describe($key, $default))
            ->hintColor(fn (mixed $state): string => $this->fromState($key, $state) == $default ? 'gray' : 'warning')
            ->hintAction(Action::make("reset_{$alias}")->label('Use default')->icon('heroicon-m-arrow-uturn-left')->link()
                ->visible(fn (mixed $state): bool => $this->fromState($key, $state) != $default)
                ->action(fn (Set $set): mixed => $set($alias, $default)))
            ->live(onBlur: true);
    }

    private static function describe(string $key, mixed $value): string
    {
        $setting = SettingsRegistry::find($key);

        return match (true) {
            is_bool($value) => $value ? 'on' : 'off',
            $value === '' || $value === null => 'empty',
            isset($setting['options']) && is_string($value) => $setting['options'][$value] ?? $value,
            is_array($value) => count($value).' '.(count($value) === 1 ? 'entry' : 'entries'),
            default => (string) (is_scalar($value) ? $value : json_encode($value)),
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function toState(array $values): array
    {
        $state = [];
        foreach ($values as $key => $value) {
            $state[self::alias($key)] = (SettingsRegistry::find($key)['secret'] ?? false) ? '' : $value;
        }

        return $state;
    }

    private function fromState(string $key, mixed $state): mixed
    {
        return match (SettingsRegistry::find($key)['control']) {
            'toggle' => (bool) $state,
            'number' => is_numeric($state) ? (int) $state : $state,
            'tags' => array_values(array_unique(array_filter(array_map(static fn (mixed $d): string => ltrim(mb_strtolower(trim((string) $d)), '@'), (array) $state),
                static fn (string $d): bool => preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $d) === 1))),
            'countries', 'languages' => array_values(array_map('strval', (array) $state)),
            default => is_string($state) ? trim($state) : ($state ?? ''),
        };
    }

    private static function alias(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    private function staff(): ?Staff
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff : null;
    }
}
