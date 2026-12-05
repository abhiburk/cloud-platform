<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotificationChannels;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Notifications\Application\ChannelMessages;
use Modules\Notifications\Domain\NotificationChannel;

/**
 * Settings → Notification channels (as CloudBill's): how messages are delivered. Email is built in (Settings → Email
 * delivery); SMS, WhatsApp and push go through an HTTP relay to the operator's gateway, or the log while trying it.
 * Settings are stored encrypted and never shown again. Admins only.
 */
class NotificationChannelResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = NotificationChannel::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Notification channels';

    protected static ?string $modelLabel = 'notification channel';

    protected static ?int $navigationSort = 3;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'How notifications are delivered. Email is built in (Settings → Email delivery); add SMS, WhatsApp or push through your gateway. Delivery settings are encrypted and never shown again after saving.';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(3)->schema([
                TextInput::make('code')->required()->maxLength(60)->regex('/^[a-z0-9][a-z0-9_-]*$/')->unique(ignoreRecord: true)->disabledOn('edit')
                    ->helperText('Lowercase; it never changes.'),
                Select::make('channel')->options(array_diff_key(NotificationChannel::CHANNELS, ['email' => true]))->required()->native(false)->disabledOn('edit')
                    ->helperText('What it delivers.'),
                Select::make('adapter')->options(array_diff_key(NotificationChannel::ADAPTERS, ['mail' => true]))->default('http_relay')->required()->native(false)->live()
                    ->helperText('How it is sent.'),
            ]),
            TextInput::make('name')->required()->maxLength(120)->placeholder('SMS via our gateway'),
            KeyValue::make('settings')->keyLabel('Setting')->valueLabel('Value')->visible(fn (Get $get): bool => $get('adapter') === 'http_relay')
                ->helperText('url and secret (required), sender_id and timeout_seconds (optional). Stored encrypted, never shown again; when editing, leave empty to keep them, or enter all of them to replace them.'),
            Grid::make(2)->schema([
                Toggle::make('is_default')->label('Default for its kind')->helperText('Used when there are several channels of one kind.'),
                Toggle::make('status')->label('Active')->default(true)->formatStateUsing(fn (mixed $state): bool => $state === null || $state === 'active' || $state === true)
                    ->dehydrateStateUsing(fn (bool $state): string => $state ? 'active' : 'disabled'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at')
            ->columns([
                TextColumn::make('name')->weight('semibold')->description(fn (NotificationChannel $c): string => $c->code)->searchable(),
                TextColumn::make('channel')->badge()->color('gray')->formatStateUsing(fn (string $state): string => NotificationChannel::CHANNELS[$state] ?? $state),
                TextColumn::make('adapter')->formatStateUsing(fn (string $state): string => explode(' (', NotificationChannel::ADAPTERS[$state] ?? $state)[0]),
                IconColumn::make('is_default')->label('Default')->boolean(),
                TextColumn::make('status')->badge()->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray')->formatStateUsing(fn (string $state): string => ucfirst($state)),
            ])
            ->recordUrl(fn (NotificationChannel $record): string => self::getUrl('view', ['record' => $record]))
            ->recordActions([self::editAction(), ActionGroup::make(self::moreActions())->tooltip('More actions')]);
    }

    public static function editAction(): EditAction
    {
        return EditAction::make()->icon('heroicon-o-pencil-square')->visible(fn (NotificationChannel $record): bool => $record->adapter !== 'mail')
            ->using(function (NotificationChannel $record, array $data): NotificationChannel {
                $settings = (array) ($data['settings'] ?? []);
                unset($data['settings']);
                $record->fill($data);
                if (array_filter($settings, static fn (mixed $v): bool => trim((string) $v) !== '') !== []) {
                    $record->storeSettings($settings);   // entries replace all settings; empty keeps them
                }
                $record->save();
                self::oneDefault($record);

                return $record;
            });
    }

    /** @return list<Action> */
    public static function moreActions(): array
    {
        return [
            Action::make('test')->label('Send a test')->icon('heroicon-o-paper-airplane')->visible(fn (NotificationChannel $record): bool => $record->adapter !== 'mail')
                ->schema([TextInput::make('to')->label('Send to')->required()->helperText('A mobile number with its country code (+919820012345), or for push the account id your gateway knows.')])
                ->action(function (NotificationChannel $record, array $data): void {
                    $delivery = app(ChannelMessages::class)->deliver($record, null, 'test', (string) $data['to'], 'This is a test from '.config('app.name').'. If you got it, the channel works.');
                    $delivery->status === 'sent'
                        ? Notification::make()->success()->title('Test sent')->body('Check the message arrived.')->send()
                        : Notification::make()->danger()->title('The test was not sent')->body((string) $delivery->error)->persistent()->send();
                }),
            DeleteAction::make()->visible(fn (NotificationChannel $record): bool => $record->adapter !== 'mail'),
        ];
    }

    /** One default per kind. */
    public static function oneDefault(Model $record): void
    {
        if ($record instanceof NotificationChannel && $record->is_default) {
            NotificationChannel::query()->where('channel', $record->channel)->whereKeyNot($record->id)->update(['is_default' => false]);
        }
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageNotificationChannels::route('/'), 'view' => Pages\ViewNotificationChannel::route('/{record}')];
    }
}
