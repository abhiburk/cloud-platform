<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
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
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\PortalMessage;

/**
 * Settings → Email templates (docs/ADMIN_PLAN.md §7.6): every customer email with its subject and text, the default
 * until staff reword it; search, filters, preview as sent, and reset to default. Admins only.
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
    public const string DESCRIPTION = 'The emails customers get, ready to use. Reword any of them with {{variables}}; Reset to default brings the original text back.';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (?EmailTemplate $record): string => 'Variables: '.implode(', ', array_map(static fn (string $v): string => '{{'.$v.'}}', array_keys(self::variables($record))))
                .'. {{body}} is the portal\'s own sentence for this event (with amounts and dates). Separate paragraphs with a blank line; the greeting button and sign-off are added for you.'),
            TextInput::make('subject')->required()->maxLength(200),
            Textarea::make('body')->label('Text')->required()->rows(12)->maxLength(5000),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('category')->defaultGroup(Group::make('category')->label(''))->paginated([25, 50, 100])->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('name')->label('Email')->weight('semibold')->searchable()->sortable()->description(fn (EmailTemplate $t): ?string => $t->description),
                TextColumn::make('subject')->searchable()->limit(60)->color('gray')
                    ->formatStateUsing(fn (string $state): string => $state === '{{subject}}' ? 'The event\'s own title' : $state),
                TextColumn::make('key')->fontFamily('mono')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('body')->searchable()->toggleable(isToggledHiddenByDefault: true)->limit(80),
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
                EditAction::make()->slideOver()->modalHeading(fn (EmailTemplate $record): string => $record->name),
                Action::make('preview')->label('Preview')->icon('heroicon-o-eye')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                    ->modalHeading(fn (EmailTemplate $record): string => 'Preview: '.$record->name)->modalContent(fn (EmailTemplate $record): HtmlString => self::preview($record)),
                Action::make('reset')->label('Reset to default')->icon('heroicon-o-arrow-uturn-left')->color('gray')->requiresConfirmation()
                    ->visible(fn (EmailTemplate $record): bool => self::customised($record))
                    ->modalDescription('Replaces your subject and text with the original ones.')
                    ->action(function (EmailTemplate $record): void {
                        $default = EmailCatalog::all()[$record->key] ?? null;
                        if ($default !== null) {
                            $record->update(['subject' => $default['subject'], 'body' => $default['body']]);
                            Notification::make()->success()->title('Back to the default text')->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListEmailTemplates::route('/')];
    }

    /** The email as a customer gets it, with sample values. */
    public static function preview(EmailTemplate $template): HtmlString
    {
        $vars = self::variables($template);
        $staff = auth('staff')->user();
        $mail = (new PortalMessage(Category::Resources, $vars['subject'], $vars['body'], '/', 'info', null, template: $template->key, vars: $vars))
            ->toMail($staff instanceof Staff ? $staff : new Staff);

        return new HtmlString('<p style="margin:0 0 .75rem;font-size:.875rem"><strong>Subject:</strong> '.e($mail->subject).'</p>'
            .'<iframe title="Email preview" sandbox srcdoc="'.e((string) $mail->render()).'" style="width:100%;height:32rem;border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;background:#fff"></iframe>');
    }

    /** @return array<string, string> */
    private static function variables(?EmailTemplate $template): array
    {
        return $template === null ? EmailCatalog::STANDARD : (EmailCatalog::all()[$template->key]['variables'] ?? EmailCatalog::STANDARD);
    }

    private static function customised(EmailTemplate $t): bool
    {
        $d = EmailCatalog::all()[$t->key] ?? null;

        return $d !== null && ($d['subject'] !== $t->subject || $d['body'] !== $t->body);
    }

    /** @return list<string> */
    private static function customisedKeys(): array
    {
        return array_values(EmailTemplate::query()->get()->filter(fn (EmailTemplate $t): bool => self::customised($t))->pluck('key')->all());
    }
}
