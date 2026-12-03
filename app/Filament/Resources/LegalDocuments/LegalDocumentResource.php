<?php

declare(strict_types=1);

namespace App\Filament\Resources\LegalDocuments;

use App\Filament\Resources\LegalDocuments\Pages\CreateLegalDocument;
use App\Filament\Resources\LegalDocuments\Pages\EditLegalDocument;
use App\Filament\Resources\LegalDocuments\Pages\ListLegalDocuments;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use Modules\Site\Domain\LegalAcceptance;
use Modules\Site\Domain\LegalDocument;
use Modules\Site\Domain\LegalKind;

/**
 * Terms, privacy policy and other legal documents, versioned. A published version never changes ("New version" starts
 * the next draft) and cannot be deleted, because acceptances point to it. Content is written here or hosted elsewhere.
 */
class LegalDocumentResource extends Resource
{
    protected static ?string $model = LegalDocument::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Terms, privacy and other documents customers accept. A published version never changes; publish a new one instead.';

    protected static ?string $navigationLabel = 'Legal documents';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        $locked = static fn (?LegalDocument $record): bool => $record?->isPublished() === true;

        return $schema->columns(1)->components([
            Section::make('Document')->columns(3)->disabled($locked)->schema([
                Select::make('kind')->options(collect(LegalKind::cases())->mapWithKeys(fn (LegalKind $k) => [$k->value => $k->title()])->all())
                    ->required()->native(false)->live()
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('title', LegalKind::tryFrom((string) $state)?->title())),
                TextInput::make('title')->required()->maxLength(120),
                TextInput::make('version')->required()->maxLength(30)->placeholder('2026-12')
                    ->helperText('Shown to customers and recorded with every acceptance.')
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('kind', $get('kind'))),
                DateTimePicker::make('effective_at')->label('Takes effect')->required()->default(now())->seconds(false)
                    ->helperText('It replaces the previous version from this moment, once published.'),
                Toggle::make('requires_acceptance')->label('Existing users must accept it')->inline(false)
                    ->helperText('Signed-in users are asked to accept this version before going on. Leave off for small corrections.'),
            ]),
            Section::make('Content')->disabled($locked)->schema([
                Radio::make('source')->options(['written' => 'Write it here', 'external' => 'Link to a page hosted elsewhere'])->inline()->live()->dehydrated(false)
                    ->afterStateHydrated(fn (Radio $component, ?LegalDocument $record) => $component->state($record?->external_url !== null ? 'external' : 'written')),
                RichEditor::make('content')->hiddenLabel()->required(fn (Get $get) => $get('source') !== 'external')->visible(fn (Get $get) => $get('source') !== 'external')
                    ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList', 'blockquote'], ['undo', 'redo']]),
                TextInput::make('external_url')->label('Address')->url()->required(fn (Get $get) => $get('source') === 'external')
                    ->visible(fn (Get $get) => $get('source') === 'external')->placeholder('https://example.com/legal/terms'),
            ]),
        ]);
    }

    /**
     * Keeps exactly one of content / external_url, as the database requires.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function body(array $data): array
    {
        if (filled($data['external_url'] ?? null)) {
            $data['content'] = null;
        } else {
            $data['external_url'] = null;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('effective_at', 'desc')
            ->columns([
                TextColumn::make('kind')->formatStateUsing(fn (LegalKind $state): string => $state->title())->sortable(),
                TextColumn::make('version')->fontFamily('mono')->searchable(),
                TextColumn::make('status')->badge()->state(fn (LegalDocument $record): string => self::status($record))
                    ->color(fn (string $state): string => match ($state) {
                        'In force' => 'success', 'Scheduled' => 'info', 'Draft' => 'warning', default => 'gray'
                    }),
                TextColumn::make('effective_at')->label('Takes effect')->dateTime('j M Y, H:i')->sortable(),
                IconColumn::make('requires_acceptance')->label('Re-accept')->boolean(),
                TextColumn::make('accepted')->label('Accepted by')->state(fn (LegalDocument $record): int => LegalAcceptance::query()->where('legal_document_id', $record->id)->count()),
            ])
            ->recordActions([
                Action::make('publish')->icon(Heroicon::OutlinedCheckBadge)->color('success')->visible(fn (LegalDocument $record) => ! $record->isPublished())
                    ->requiresConfirmation()->modalDescription('Once published this version cannot be changed. It takes effect at the date you chose.')
                    ->action(function (LegalDocument $record): void {
                        $record->forceFill(['published_at' => now()])->save();
                        Notification::make()->success()->title("{$record->title} {$record->version} published")->send();
                    }),
                Action::make('newVersion')->label('New version')->icon(Heroicon::OutlinedDocumentDuplicate)->visible(fn (LegalDocument $record) => $record->isPublished())
                    ->action(function (LegalDocument $record) {
                        $draft = $record->replicate(['published_at', 'requires_acceptance']);
                        $draft->version = now()->format('Y-m-d-His');
                        $draft->effective_at = now()->toImmutable();
                        $draft->save();

                        return redirect(self::getUrl('edit', ['record' => $draft]));
                    }),
                EditAction::make()->visible(fn (LegalDocument $record) => ! $record->isPublished()),
                DeleteAction::make()->visible(fn (LegalDocument $record) => ! $record->isPublished()),
            ]);
    }

    public static function status(LegalDocument $record): string
    {
        if (! $record->isPublished()) {
            return 'Draft';
        }
        if ($record->effective_at->isFuture()) {
            return 'Scheduled';
        }

        return LegalDocument::current($record->kind)?->id === $record->id ? 'In force' : 'Superseded';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLegalDocuments::route('/'),
            'create' => CreateLegalDocument::route('/create'),
            'edit' => EditLegalDocument::route('/{record}/edit'),
        ];
    }
}
