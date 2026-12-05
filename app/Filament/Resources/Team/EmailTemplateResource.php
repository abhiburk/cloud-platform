<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\ChannelTemplate;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Domain\EmailTemplateTranslation;
use Modules\Notifications\Domain\NotificationChannel;
use Modules\Notifications\Messages\TemplatedEmail;
use Modules\Site\Application\Languages;
use Modules\Site\Domain\Brand;

/**
 * Settings → Email templates (docs/PLATFORM_SETTINGS_PLAN.md §2): every email the portal sends with its subject and
 * text, the default until staff reword it (rich text, variables from a panel); preview as sent, send a test, reset to
 * default. Rows hold staff's wording only (empty: the default). Admins only.
 */
class EmailTemplateResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = EmailTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Notification templates';

    protected static ?string $modelLabel = 'notification template';

    protected static ?string $pluralModelLabel = 'Notification templates';

    protected static ?string $slug = 'notification-templates';

    protected static ?int $navigationSort = 2;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Every message the portal sends, written and ready to use: the email, and the same message as SMS, WhatsApp or push where you set up a channel. Reword any of them; preview, send yourself a test; Reset to default brings the original email back.';

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * As CloudBill's notification templates: the email's identity on one row, the subject, the rich-text body with merge
     * tags (type {{ to insert one), then the variables panel (what each means, an example; click to copy).
     */
    public static function form(Schema $schema): Schema
    {
        // One column: the modal's default two would put the subject beside the body.
        return $schema->columns(1)->components([
            // As CloudBill's notification templates: Key · Channel · Language on one row, each with a one-line hint.
            Grid::make(3)->schema([
                TextInput::make('key')->disabled()->dehydrated(false)->helperText('How the portal names this message.')
                    ->formatStateUsing(fn (?EmailTemplate $record): string => $record->key ?? ''),
                Select::make('channel')->options(fn (): array => self::channels())->default('email')->selectablePlaceholder(false)->native(false)->live()
                    ->helperText('Email, or a text channel you set up.')
                    ->afterStateUpdated(fn (Get $get, Set $set, ?EmailTemplate $record) => self::load($get, $set, $record)),
                Select::make('language')->options(fn (): array => app(Languages::class)->offered())->default('en')->selectablePlaceholder(false)->native(false)->live()
                    ->helperText('English is used where none is in theirs.')
                    ->afterStateUpdated(fn (Get $get, Set $set, ?EmailTemplate $record) => self::load($get, $set, $record)),
            ]),
            TextInput::make('subject')->required(fn (Get $get): bool => self::isEmail($get))->visible(fn (Get $get): bool => self::isEmail($get))->maxLength(200)
                ->helperText('Plain text. Type variables as {{ name }}.'),
            RichEditor::make('body')->label('Body')->required(fn (Get $get): bool => self::isEmail($get))->visible(fn (Get $get): bool => self::isEmail($get))
                ->toolbarButtons([['bold', 'italic', 'underline', 'strike', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList', 'blockquote', 'horizontalRule'], ['undo', 'redo']])
                ->mergeTags(fn (?EmailTemplate $record): array => array_combine(array_keys(self::variables($record)), array_map(static fn (string $v): string => self::label($v), array_keys(self::variables($record)))))
                ->helperText('Type {{ to insert a variable. Sent as a formatted email with a plain-text version; the button and the footer are added for you.'),
            Textarea::make('text')->label('Text')->rows(4)->maxLength(1000)->visible(fn (Get $get): bool => ! self::isEmail($get))
                ->helperText('Plain text; type variables as {{ name }}. Keep an SMS short (160 characters is one part). Empty: this message isn\'t sent on this channel.'),
            View::make('filament.components.template-variables')->viewData(fn (?EmailTemplate $record): array => ['groups' => self::variableGroups($record)]),
        ]);
    }

    /** @return array<string, string> Email, and the text channels set up (Settings → Notification channels) */
    public static function channels(): array
    {
        $active = NotificationChannel::query()->where('status', 'active')->where('channel', '!=', 'email')->distinct()->pluck('channel')->all();

        return ['email' => 'Email', ...array_intersect_key(NotificationChannel::CHANNELS, array_flip($active))];
    }

    private static function isEmail(Get $get): bool
    {
        return ($get('channel') ?? 'email') === 'email';
    }

    /** Choosing a channel or language loads its wording (the English text to start a translation from). */
    private static function load(Get $get, Set $set, ?EmailTemplate $record): void
    {
        if ($record === null) {
            return;
        }
        $language = (string) ($get('language') ?? 'en');
        $channel = (string) ($get('channel') ?? 'email');
        if ($channel === 'email') {
            $wording = self::fill($record, $language);
            $set('subject', $wording['subject']);
            $set('body', $wording['body']);

            return;
        }
        $set('text', (string) ChannelTemplate::query()->where('key', $record->key)->where('channel', $channel)->where('locale', $language)->value('body'));
    }

    /** @return list<array{title: string, hint: string, variables: array<string, array{0: string, 1: string}>}> */
    public static function variableGroups(?EmailTemplate $record): array
    {
        $all = self::variables($record);
        $own = array_diff_key($all, EmailCatalog::STANDARD);
        $describe = static fn (array $vars): array => array_map(static fn (string $name, string $example): array => [$name, [self::MEANINGS[$name] ?? self::label($name), $example]], array_keys($vars), $vars);
        $groups = [];
        if ($own !== []) {
            $groups[] = ['title' => 'This email', 'hint' => $record === null ? '' : (EmailCatalog::all()[$record->key]['when'] ?? ''), 'variables' => array_column($describe($own), 1, 0)];
        }
        $groups[] = ['title' => 'Every email', 'hint' => 'Available in all emails', 'variables' => array_column($describe(EmailCatalog::STANDARD), 1, 0)];

        return $groups;
    }

    /** What the common variables mean (the others are named plainly). */
    private const array MEANINGS = [
        'name' => 'The person\'s name', 'organization' => 'Their organization', 'brand' => 'Your product name (Branding)', 'link' => 'The portal page this is about',
        'support_email' => 'Your support email (Branding)', 'subject' => 'The portal\'s own title for this event', 'body' => 'The portal\'s own sentence for this event (amounts, dates)',
        'machine' => 'Machine name', 'ip' => 'IP address', 'error' => 'What the cloud reported', 'when' => 'When it happens, in the person\'s time zone',
        'message' => 'The announcement\'s message', 'title' => 'The announcement\'s title', 'email' => 'The email address', 'role' => 'Role in the organization',
        'expires_minutes' => 'Minutes the link works', 'expires' => 'When the invitation expires', 'ticket' => 'Ticket number', 'ticket_subject' => 'Ticket subject',
    ];

    /**
     * The form shows the wording in use (staff's, else the default) as rich text.
     *
     * A language's translation, or the English text to translate from.
     *
     * @return array{subject: string, body: string, language: string, channel: string}
     */
    public static function fill(EmailTemplate $record, string $language = 'en'): array
    {
        $default = EmailCatalog::all()[$record->key];
        $translation = $language === 'en' ? null : EmailTemplateTranslation::query()->where('key', $record->key)->where('locale', $language)->first();

        return ['subject' => $translation->subject ?? $record->subject ?? $default['subject'],
            'body' => EmailTemplates::toHtml($translation->body ?? $record->body ?? $default['body']), 'language' => $language, 'channel' => 'email'];
    }

    /**
     * Saves the wording for the chosen language: English as before; another language as its translation (removed when
     * it is the English text unchanged, so that language gets English).
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(EmailTemplate $record, array $data): void
    {
        $language = (string) ($data['language'] ?? 'en');
        $channel = (string) ($data['channel'] ?? 'email');
        if ($channel !== 'email') {
            $text = trim((string) ($data['text'] ?? ''));
            $text === ''
                ? ChannelTemplate::query()->where('key', $record->key)->where('channel', $channel)->where('locale', $language)->delete()
                : DB::table('channel_templates')->updateOrInsert(['key' => $record->key, 'channel' => $channel, 'locale' => $language], ['body' => $text, 'updated_at' => now()]);

            return;
        }
        if ($language === 'en') {
            $record->update(self::wording($record, $data));

            return;
        }
        $english = self::fill($record);
        $subject = trim((string) ($data['subject'] ?? ''));
        $body = (string) ($data['body'] ?? '');
        if ($subject === $english['subject'] && self::same($body, $english['body'])) {
            EmailTemplateTranslation::query()->where('key', $record->key)->where('locale', $language)->delete();

            return;
        }
        DB::table('email_template_translations')->updateOrInsert(['key' => $record->key, 'locale' => $language], ['subject' => $subject, 'body' => $body, 'updated_at' => now()]);
    }

    /**
     * Saves staff's wording; what equals the default is stored as empty (so later improvements to the default apply).
     *
     * @param  array<string, mixed>  $data
     * @return array{subject: ?string, body: ?string}
     */
    public static function wording(EmailTemplate $record, array $data): array
    {
        $default = EmailCatalog::all()[$record->key];
        $subject = trim((string) ($data['subject'] ?? ''));
        $body = (string) ($data['body'] ?? '');

        return ['subject' => $subject === $default['subject'] ? null : $subject,
            'body' => self::same($body, EmailTemplates::toHtml($default['body'])) ? null : $body];
    }

    private static function same(string $a, string $b): bool
    {
        $norm = static fn (string $h): string => (string) preg_replace('/\s+/', ' ', trim(RichContentRenderer::make($h)->toUnsafeHtml()));

        return $norm($a) === $norm($b);
    }

    private static function label(string $variable): string
    {
        return ucfirst(str_replace('_', ' ', $variable));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('category')->defaultGroup(Group::make('category')->label(''))->paginated([25, 50, 100])->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('name')->label('Email')->weight('semibold')->searchable()->sortable()->description(fn (EmailTemplate $t): ?string => $t->description),
                TextColumn::make('subject')->state(fn (EmailTemplate $t): string => $t->subject ?? EmailCatalog::all()[$t->key]['subject'] ?? '')->limit(60)->color('gray')
                    ->formatStateUsing(fn (string $state): string => $state === '{{subject}}' ? 'The event\'s own title' : $state),
                TextColumn::make('key')->fontFamily('mono')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channels')->label('Channels')->badge()->color('gray')
                    ->state(fn (EmailTemplate $t): array => ['Email', ...ChannelTemplate::query()->where('key', $t->key)->distinct()->orderBy('channel')->pluck('channel')
                        ->map(static fn (string $c): string => NotificationChannel::CHANNELS[$c] ?? $c)->all()]),
                TextColumn::make('languages')->label('Translations')->badge()->color('gray')->placeholder('—')
                    ->state(fn (EmailTemplate $t): array => EmailTemplateTranslation::query()->where('key', $t->key)->orderBy('locale')->pluck('locale')->map(static fn (string $l): string => strtoupper($l))->all())
                    ->visible(fn (): bool => count(app(Languages::class)->offered()) > 1),
                TextColumn::make('wording')->label('Text')->badge()->state(fn (EmailTemplate $t): string => self::customised($t) ? 'Customised' : 'Default')
                    ->color(fn (string $state): string => $state === 'Customised' ? 'success' : 'gray'),
                TextColumn::make('is_live')->label('Sent')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Sent' : 'Coming')->color(fn (bool $state): string => $state ? 'gray' : 'info'),
                TextColumn::make('updated_at')->label('Changed')->since()->dateTimeTooltip()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category')->options(fn (): array => EmailTemplate::query()->distinct()->orderBy('category')->pluck('category', 'category')->all()),
                TernaryFilter::make('customised')->label('Text')->trueLabel('Customised')->falseLabel('Default')
                    ->queries(true: fn (Builder $q) => $q->whereIn('key', self::customisedKeys()), false: fn (Builder $q) => $q->whereNotIn('key', self::customisedKeys())),
                TernaryFilter::make('is_live')->label('Sent')->trueLabel('Sent today')->falseLabel('Coming with a feature'),
            ])
            ->recordUrl(fn (EmailTemplate $record): string => self::getUrl('view', ['record' => $record]))
            ->recordActions([self::editAction(), ActionGroup::make(self::moreActions())->tooltip('More actions')]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListEmailTemplates::route('/'), 'view' => Pages\ViewEmailTemplate::route('/{record}')];
    }

    /** Edit: CloudBill's layout, in a modal. What equals the default is stored as empty (later improvements apply). */
    public static function editAction(): EditAction
    {
        return EditAction::make()->icon('heroicon-o-pencil-square')->modalHeading(fn (EmailTemplate $record): string => 'Edit: '.$record->name)
            ->fillForm(fn (EmailTemplate $record): array => self::fill($record))
            ->using(function (EmailTemplate $record, array $data): EmailTemplate {
                self::save($record, $data);

                return $record;
            });
    }

    /** @return list<Action> the actions under the three dots */
    public static function moreActions(): array
    {
        return [
            Action::make('preview')->label('Preview')->icon('heroicon-o-eye')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                ->modalHeading(fn (EmailTemplate $record): string => 'Preview: '.$record->name)->modalContent(fn (EmailTemplate $record): HtmlString => self::preview($record)),
            Action::make('test')->label('Send test to me')->icon('heroicon-o-paper-airplane')
                ->requiresConfirmation()->modalDescription(fn (): string => 'Sends this email with sample values to '.((string) auth('staff')->user()?->email ?: 'you').'.')
                ->action(function (EmailTemplate $record): void {
                    $staff = auth('staff')->user();
                    if (! $staff instanceof Staff) {
                        return;
                    }
                    $staff->notify(new TemplatedEmail($record->key, self::variables($record), ['Open in '.Brand::current()->name, rtrim((string) config('app.frontend_url'), '/').'/']));
                    Notification::make()->success()->title('Test email sent')->body("Check {$staff->email}.")->send();
                }),
            Action::make('reset')->label('Reset to default')->icon('heroicon-o-arrow-uturn-left')->color('danger')->requiresConfirmation()
                ->visible(fn (EmailTemplate $record): bool => self::customised($record))
                ->modalDescription('Replaces your subject and text with the original ones.')
                ->action(function (EmailTemplate $record): void {
                    $record->update(['subject' => null, 'body' => null]);
                    Notification::make()->success()->title('Back to the default text')->send();
                }),
        ];
    }

    /** The email as it is sent, with sample values. */
    public static function preview(EmailTemplate $template): HtmlString
    {
        $mail = EmailTemplates::mail($template->key, self::variables($template), ['Open in '.Brand::current()->name, rtrim((string) config('app.frontend_url'), '/').'/']);

        return new HtmlString('<p style="margin:0 0 .75rem;font-size:.875rem"><strong>Subject:</strong> '.e($mail->subject).'</p>'
            .'<iframe title="Email preview" sandbox srcdoc="'.e((string) $mail->render()).'" style="width:100%;height:36rem;border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;background:#fff"></iframe>');
    }

    /** @return array<string, string> */
    private static function variables(?EmailTemplate $template): array
    {
        return $template === null ? EmailCatalog::STANDARD : (EmailCatalog::all()[$template->key]['variables'] ?? EmailCatalog::STANDARD);
    }

    public static function customised(EmailTemplate $t): bool
    {
        return $t->subject !== null || $t->body !== null;
    }

    /** @return list<string> */
    private static function customisedKeys(): array
    {
        return array_values(EmailTemplate::query()->where(fn (Builder $q) => $q->whereNotNull('subject')->orWhereNotNull('body'))->pluck('key')->all());
    }
}
