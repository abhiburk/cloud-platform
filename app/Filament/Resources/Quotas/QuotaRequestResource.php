<?php

declare(strict_types=1);

namespace App\Filament\Resources\Quotas;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Modules\Quotas\Application\QuotaRequests;
use Modules\Quotas\Domain\QuotaRequest;

/** Customers asking for higher limits: approve (it becomes the organization's override) or decline, with a note. */
class QuotaRequestResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = QuotaRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Customers asking for higher limits. Approve with a new limit or decline with a reason; they are told by email.';

    protected static ?string $navigationLabel = 'Quota requests';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $waiting = QuotaRequest::query()->where('status', 'pending')->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['organization', 'requester']))
            ->columns([
                TextColumn::make('organization.name')->label('Organization')->weight('semibold')
                    ->url(fn (QuotaRequest $r): string => OrganizationResource::getUrl('view', ['record' => $r->organization_id])),
                TextColumn::make('resource')->formatStateUsing(fn (string $state): string => QuotaOptions::label($state))
                    ->description(fn (QuotaRequest $r): ?string => $r->region_id === null ? null : (QuotaOptions::regions()[$r->region_id] ?? null)),
                TextColumn::make('requested_limit')->label('From → to')->state(fn (QuotaRequest $r): string => ($r->current_limit ?? 'none').' → '.$r->requested_limit),
                TextColumn::make('reason')->wrap()->limit(160)->description(fn (QuotaRequest $r): ?string => $r->requester?->email),
                TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    'pending' => 'warning', 'approved' => 'success', 'declined' => 'danger', default => 'gray'
                })
                    ->description(fn (QuotaRequest $r): ?string => $r->decision_note),
                TextColumn::make('created_at')->label('Asked')->dateTime('j M Y, H:i')->sortable(),
            ])
            ->filters([SelectFilter::make('status')->options(['pending' => 'Waiting', 'approved' => 'Approved', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn'])->default('pending')])
            ->recordActions([
                Action::make('approve')->icon(Heroicon::OutlinedCheck)->color('success')->visible(fn (QuotaRequest $r): bool => $r->status === 'pending')
                    ->fillForm(fn (QuotaRequest $r): array => ['limit' => $r->requested_limit])
                    ->schema([TextInput::make('limit')->label('New limit')->integer()->minValue(0)->maxValue(10000000)->required()->helperText('What was asked, or another number.'),
                        Textarea::make('note')->label('Note to the customer (optional)')->maxLength(500)])
                    ->action(function (QuotaRequest $record, array $data, QuotaRequests $requests): void {
                        $requests->approve($record, self::staffName(), (int) $data['limit'], ($data['note'] ?? '') !== '' ? (string) $data['note'] : null);
                        Notification::make()->success()->title('Limit raised')->send();
                    }),
                Action::make('decline')->icon(Heroicon::OutlinedXMark)->color('danger')->visible(fn (QuotaRequest $r): bool => $r->status === 'pending')
                    ->schema([Textarea::make('note')->label('Why (shown to the customer)')->required()->maxLength(500)])
                    ->action(function (QuotaRequest $record, array $data, QuotaRequests $requests): void {
                        $requests->decline($record, self::staffName(), (string) $data['note']);
                        Notification::make()->success()->title('Request declined')->send();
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
        return ['index' => Pages\ManageQuotaRequests::route('/')];
    }
}
