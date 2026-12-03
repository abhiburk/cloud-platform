<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use App\Models\StaffRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** The team (docs/ADMIN_PLAN.md §7.3): staff, their role (what they see) and whether they can sign in. Admins only. */
class StaffResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Staff::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Team';

    protected static ?string $modelLabel = 'staff member';

    protected static ?string $pluralModelLabel = 'Team';

    protected static ?string $slug = 'team';

    protected static ?int $navigationSort = 0;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Who works in the admin and what each role sees. Every change staff make is in the audit log.';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('email')->email()->required()->maxLength(190)->unique(ignoreRecord: true)->disabledOn('edit'),
            Select::make('role')->options(collect(StaffRole::cases())->mapWithKeys(fn (StaffRole $r): array => [$r->value => $r->label().' — '.$r->description()])->all())
                ->required()->default(StaffRole::Support->value)->native(false)->columnSpanFull()
                ->disabled(fn (?Staff $record): bool => $record?->is(auth('staff')->user()) ?? false)->helperText('You can\'t change your own role.'),
            Toggle::make('is_active')->label('Can sign in')->default(true)
                ->disabled(fn (?Staff $record): bool => $record?->is(auth('staff')->user()) ?? false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name', 'asc')->paginated(false)->columns([
            TextColumn::make('name')->weight('semibold')->searchable()->description(fn (Staff $s): string => $s->email),
            TextColumn::make('role')->badge()->formatStateUsing(fn (StaffRole $state): string => $state->label())
                ->color(fn (StaffRole $state): string => $state === StaffRole::Admin ? 'warning' : 'gray'),
            IconColumn::make('app_authentication_secret')->label('Two-factor')->boolean()->state(fn (Staff $s): bool => $s->app_authentication_secret !== null),
            IconColumn::make('is_active')->label('Can sign in')->boolean(),
            TextColumn::make('last_signed_in_at')->label('Last signed in')->since()->dateTimeTooltip()->placeholder('Never'),
        ])->recordActions([
            EditAction::make(),
            // Lost phone: they set up two-factor again at their next sign-in.
            Action::make('resetTwoFactor')->label('Reset two-factor')->icon('heroicon-o-key')->color('gray')->requiresConfirmation()
                ->visible(fn (Staff $record): bool => $record->app_authentication_secret !== null && ! $record->is(auth('staff')->user()))
                ->action(function (Staff $record): void {
                    $record->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
                    Notification::make()->success()->title("{$record->name} sets up two-factor again at the next sign-in")->send();
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageStaff::route('/')];
    }
}
