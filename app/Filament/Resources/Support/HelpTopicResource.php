<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Support\Domain\HelpTopic;
use Modules\Support\Domain\Ticket;

/** Topics the help guides are grouped in (the cards on Support). */
class HelpTopicResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = HelpTopic::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Topics that group the help guides customers see.';

    protected static ?string $navigationLabel = 'Help topics';

    protected static ?int $navigationSort = 5;

    /** Shown under Help guides in the menu. */
    protected static ?string $navigationParentItem = 'Help guides';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(80),
            TextInput::make('slug')->required()->maxLength(80)->regex('/^[a-z0-9-]+$/')->unique(ignoreRecord: true)->helperText('In the address: lowercase letters, numbers and dashes.'),
            TextInput::make('description')->maxLength(255)->columnSpanFull(),
            Select::make('ticket_category')->label('Suggest for tickets about')->options(Ticket::CATEGORIES)->placeholder('No category')
                ->helperText('Its guides are suggested on New ticket for this category.'),
            TextInput::make('sort')->integer()->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (HelpTopic $t): string => $t->slug),
            TextColumn::make('ticket_category')->label('Suggested for')->formatStateUsing(fn (?string $state): string => Ticket::CATEGORIES[$state] ?? '—')->placeholder('—'),
            TextColumn::make('articles_count')->label('Guides')->counts('articles'),
            TextColumn::make('sort'),
        ])->recordActions([EditAction::make(), DeleteAction::make()->disabled(fn (HelpTopic $t): bool => $t->articles()->exists())
            ->tooltip(fn (HelpTopic $t): ?string => $t->articles()->exists() ? 'Move or delete its guides first.' : null)]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageHelpTopics::route('/')];
    }
}
