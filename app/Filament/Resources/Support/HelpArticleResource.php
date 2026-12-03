<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Modules\Support\Domain\HelpArticle;
use Modules\Support\Domain\HelpTopic;

/** Help guides customers read on Support (docs/SUPPORT.md §4), in Markdown. */
class HelpArticleResource extends Resource
{
    protected static ?string $model = HelpArticle::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Guides customers read in Support before they open a ticket.';

    protected static ?string $navigationLabel = 'Help guides';

    protected static ?string $modelLabel = 'help guide';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->columnSpanFull()->schema([
                TextInput::make('title')->required()->maxLength(150)->live(onBlur: true)
                    ->afterStateUpdated(fn (?string $state, Set $set, ?HelpArticle $record) => $record === null ? $set('slug', Str::slug((string) $state)) : null),
                TextInput::make('slug')->required()->maxLength(120)->regex('/^[a-z0-9-]+$/')->unique(ignoreRecord: true),
                Select::make('topic_id')->label('Topic')->required()->options(fn (): array => HelpTopic::query()->orderBy('sort')->pluck('name', 'id')->all()),
                TextInput::make('sort')->integer()->default(0),
                TextInput::make('summary')->required()->maxLength(255)->columnSpanFull()->helperText('One line shown in lists and search results.'),
                MarkdownEditor::make('body')->label('Guide')->required()->columnSpanFull()
                    ->toolbarButtons(['heading', 'bold', 'italic', 'link', 'bulletList', 'orderedList', 'codeBlock', 'blockquote', 'undo', 'redo'])
                    ->helperText('Markdown. HTML is not allowed and is removed.'),
                Toggle::make('is_published')->label('Published')->helperText('Customers see published guides only.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('updated_at', 'desc')->columns([
            TextColumn::make('title')->weight('semibold')->searchable()->description(fn (HelpArticle $a): string => $a->summary)->wrap(),
            TextColumn::make('topic.name')->label('Topic'),
            ToggleColumn::make('is_published')->label('Published'),
            TextColumn::make('updated_at')->label('Changed')->since(),
        ])->filters([SelectFilter::make('topic_id')->label('Topic')->relationship('topic', 'name')])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListHelpArticles::route('/'), 'create' => Pages\CreateHelpArticle::route('/create'), 'edit' => Pages\EditHelpArticle::route('/{record}/edit')];
    }
}
