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
use Modules\Marketplace\Application\OneTimeServices;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Organizations\Domain\Organization;

/** One-time services ordered (docs/ADDONS.md §3): staff do the work, then mark it done, which charges it once in CloudBill. */
class OneTimeOrderResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = ServiceOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Orders';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'One-time services customers ordered (e.g. a migration): do the work, then mark it done.';

    protected static ?string $navigationLabel = 'One-time services';

    protected static ?string $modelLabel = 'one-time order';

    protected static ?int $navigationSort = 3;

    public static function getNavigationBadge(): ?string
    {
        $waiting = ServiceOrder::query()->where('status', 'requested')->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('extra'))
            ->columns([
                TextColumn::make('name')->label('Service')->weight('semibold')->description(fn (ServiceOrder $a): string => $a->extra->code),
                TextColumn::make('quantity')->label('How many'),
                TextColumn::make('details')->label('What they need')->wrap()->limit(200)->placeholder('—'),
                TextColumn::make('organization_id')->label('Organization')
                    ->formatStateUsing(fn (string $state): string => (string) Organization::query()->whereKey($state)->value('name'))
                    ->url(fn (ServiceOrder $a): string => OrganizationResource::getUrl('view', ['record' => $a->organization_id])),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => ['requested' => 'To do', 'done' => 'Done', 'cancelled' => 'Cancelled'][$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'requested' => 'warning', 'done' => 'success', default => 'gray'
                    })->description(fn (ServiceOrder $a): ?string => $a->note),
                TextColumn::make('created_at')->label('Ordered')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('done_at')->label('Done')->dateTime('j M Y, H:i')->placeholder('—')->description(fn (ServiceOrder $a): ?string => $a->done_by),
            ])
            ->filters([SelectFilter::make('status')->options(['requested' => 'To do', 'done' => 'Done', 'cancelled' => 'Cancelled'])->default('requested')])
            ->recordActions([
                Action::make('done')->label('Mark as done')->icon(Heroicon::OutlinedCheck)->color('success')->visible(fn (ServiceOrder $a): bool => $a->status === 'requested')
                    ->schema([Textarea::make('note')->label('Note to the customer (optional)')->maxLength(1000)->helperText('What was done, anything to check…')])
                    ->action(function (ServiceOrder $record, array $data, OneTimeServices $addons): void {
                        $addons->done($record, self::staffName(), ($data['note'] ?? '') !== '' ? (string) $data['note'] : null);
                        Notification::make()->success()->title('Done: charged now')->send();
                    }),
                Action::make('decline')->label('Can\'t do it')->icon(Heroicon::OutlinedXMark)->color('danger')->visible(fn (ServiceOrder $a): bool => $a->status === 'requested')
                    ->schema([Textarea::make('note')->label('Why (shown to the customer)')->required()->maxLength(1000)])
                    ->action(function (ServiceOrder $record, array $data, OneTimeServices $addons): void {
                        $addons->decline($record, self::staffName(), (string) $data['note']);
                        Notification::make()->success()->title('Cancelled; never charged')->send();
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
        return ['index' => Pages\ManageOneTimeOrders::route('/')];
    }
}
