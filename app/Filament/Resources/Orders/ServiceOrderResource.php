<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Modules\Marketplace\Application\AccountServices;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Organizations\Domain\Organization;

/** Account services organizations subscribed to (docs/ADDONS.md §2): those staff set up wait here; marking one set up starts its billing. */
class ServiceOrderResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = ServiceSubscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|\UnitEnum|null $navigationGroup = 'Orders';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Account services customers subscribed to (e.g. support plans) that the team starts by hand.';

    protected static ?string $navigationLabel = 'Account services';

    protected static ?string $modelLabel = 'account service';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $waiting = ServiceSubscription::query()->where('status', 'pending')->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('extra'))
            ->columns([
                TextColumn::make('name')->label('Service')->weight('semibold')->description(fn (ServiceSubscription $a): string => $a->extra->code),
                TextColumn::make('billing_cycle')->label('Billed')->formatStateUsing(fn (string $state): string => $state === 'annual' ? 'Yearly' : 'Monthly'),
                TextColumn::make('organization_id')->label('Organization')
                    ->formatStateUsing(fn (string $state): string => (string) Organization::query()->whereKey($state)->value('name'))
                    ->url(fn (ServiceSubscription $a): string => OrganizationResource::getUrl('view', ['record' => $a->organization_id])),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => ['pending' => 'To set up', 'active' => 'Active', 'ended' => 'Ended', 'cancelled' => 'Cancelled'][$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning', 'active' => 'success', default => 'gray'
                    })->description(fn (ServiceSubscription $a): ?string => $a->note),
                TextColumn::make('created_at')->label('Ordered')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('delivered_at')->label('Set up')->dateTime('j M Y, H:i')->placeholder('—')->description(fn (ServiceSubscription $a): ?string => $a->delivered_by),
            ])
            ->filters([SelectFilter::make('status')->options(['pending' => 'To set up', 'active' => 'Active', 'ended' => 'Ended', 'cancelled' => 'Cancelled'])->default('pending')])
            ->recordActions([
                Action::make('deliver')->label('Mark as set up')->icon(Heroicon::OutlinedCheck)->color('success')->visible(fn (ServiceSubscription $a): bool => $a->status === 'pending')
                    ->schema([Textarea::make('note')->label('Note to the customer (optional)')->maxLength(1000)->helperText('How to use it, where to sign in…')])
                    ->action(function (ServiceSubscription $record, array $data, AccountServices $addons): void {
                        $addons->deliver($record, self::staffName(), ($data['note'] ?? '') !== '' ? (string) $data['note'] : null);
                        Notification::make()->success()->title('Set up: billing starts now')->send();
                    }),
                Action::make('decline')->label('Can\'t set up')->icon(Heroicon::OutlinedXMark)->color('danger')->visible(fn (ServiceSubscription $a): bool => $a->status === 'pending')
                    ->schema([Textarea::make('note')->label('Why (shown to the customer)')->required()->maxLength(1000)])
                    ->action(function (ServiceSubscription $record, array $data, AccountServices $addons): void {
                        $addons->decline($record, self::staffName(), (string) $data['note']);
                        Notification::make()->success()->title('Cancelled; it was never billed')->send();
                    }),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    private static function staffName(): string
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff->name : 'staff';
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageServiceOrders::route('/')];
    }
}
