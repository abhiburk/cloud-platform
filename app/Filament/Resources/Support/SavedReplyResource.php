<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Support\Domain\SavedReply;

/** Replies staff use often, picked when answering a ticket. */
class SavedReplyResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = SavedReply::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookmark;

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Ready answers the team can insert into a ticket reply.';

    protected static ?string $navigationLabel = 'Saved replies';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(100)->columnSpanFull(),
            Textarea::make('body')->label('Reply')->required()->rows(8)->maxLength(10000)->columnSpanFull()
                ->helperText('{{name}} becomes the first name of whoever opened the ticket.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('title')->columns([
            TextColumn::make('title')->weight('semibold')->searchable()->description(fn (SavedReply $r): string => mb_strimwidth($r->body, 0, 120, '…')),
            TextColumn::make('updated_at')->label('Changed')->since(),
        ])->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSavedReplies::route('/')];
    }
}
