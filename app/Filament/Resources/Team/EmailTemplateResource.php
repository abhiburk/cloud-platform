<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\TemplatedEmail;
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

    protected static ?string $navigationLabel = 'Email templates';

    protected static ?string $modelLabel = 'email template';

    protected static ?string $pluralModelLabel = 'Email templates';

    protected static ?string $slug = 'email-templates';

    protected static ?int $navigationSort = 2;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Every email the portal sends, written and ready to use. Reword any of them in your own words: insert variables from the panel, preview, send yourself a test; Reset to default brings the original text back.';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (?EmailTemplate $record): string => ($record === null ? '' : (EmailCatalog::all()[$record->key]['when'] ?? '').' ')
                .'Insert variables from the panel on the right of the editor; in the subject, type them as {{name}}. The button and the footer (company, support, why it was sent) are added for you.'),
            TextInput::make('subject')->required()->maxLength(200)
                ->helperText(fn (?EmailTemplate $record): string => 'Variables: '.implode(', ', array_map(static fn (string $v): string => '{{'.$v.'}}', array_keys(self::variables($record))))),
            RichEditor::make('body')->label('Text')->required()
                ->toolbarButtons([['bold', 'italic', 'link'], ['h3', 'bulletList', 'orderedList'], ['undo', 'redo']])
                ->mergeTags(fn (?EmailTemplate $record): array => array_combine(array_keys(self::variables($record)), array_map(static fn (string $v): string => self::label($v), array_keys(self::variables($record)))))
                ->activePanel('mergeTags'),
        ]);
    }

    /**
     * The form shows the wording in use (staff's, else the default) as rich text.
     *
     * @return array{subject: string, body: string}
     */
    public static function fill(EmailTemplate $record): array
    {
        $default = EmailCatalog::all()[$record->key];

        return ['subject' => $record->subject ?? $default['subject'], 'body' => EmailTemplates::toHtml($record->body ?? $default['body'])];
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
            ->recordActions([
                EditAction::make()->slideOver()->modalWidth('4xl')->modalHeading(fn (EmailTemplate $record): string => $record->name)
                    ->fillForm(fn (EmailTemplate $record): array => self::fill($record))
                    ->using(function (EmailTemplate $record, array $data): EmailTemplate {
                        $record->update(self::wording($record, $data));

                        return $record;
                    }),
                Action::make('preview')->label('Preview')->icon('heroicon-o-eye')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                    ->modalHeading(fn (EmailTemplate $record): string => 'Preview: '.$record->name)->modalContent(fn (EmailTemplate $record): HtmlString => self::preview($record)),
                Action::make('test')->label('Send test to me')->icon('heroicon-o-paper-airplane')->color('gray')
                    ->requiresConfirmation()->modalDescription(fn (): string => 'Sends this email with sample values to '.((string) auth('staff')->user()?->email ?: 'you').'.')
                    ->action(function (EmailTemplate $record): void {
                        $staff = auth('staff')->user();
                        if (! $staff instanceof Staff) {
                            return;
                        }
                        $staff->notify(new TemplatedEmail($record->key, self::variables($record), ['Open in '.Brand::current()->name, rtrim((string) config('app.frontend_url'), '/').'/']));
                        Notification::make()->success()->title('Test email sent')->body("Check {$staff->email}.")->send();
                    }),
                Action::make('reset')->label('Reset to default')->icon('heroicon-o-arrow-uturn-left')->color('gray')->requiresConfirmation()
                    ->visible(fn (EmailTemplate $record): bool => self::customised($record))
                    ->modalDescription('Replaces your subject and text with the original ones.')
                    ->action(function (EmailTemplate $record): void {
                        $record->update(['subject' => null, 'body' => null]);
                        Notification::make()->success()->title('Back to the default text')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListEmailTemplates::route('/')];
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

    private static function customised(EmailTemplate $t): bool
    {
        return $t->subject !== null || $t->body !== null;
    }

    /** @return list<string> */
    private static function customisedKeys(): array
    {
        return array_values(EmailTemplate::query()->where(fn (Builder $q) => $q->whereNotNull('subject')->orWhereNotNull('body'))->pluck('key')->all());
    }
}
