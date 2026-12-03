<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Role;

/**
 * Customer organizations with their CloudBill status, read-only. The billing columns come from the Billing module's
 * billing_profiles table (joined here, in the admin layer, so the Organizations module stays unaware of billing).
 * Prices, balances and invoices live in CloudBill's own admin.
 */
class OrganizationResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Organization::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Every customer account: its people, machines and billing. Open one to see everything about it.';

    public static function getEloquentQuery(): Builder
    {
        $columns = ['customer_type', 'payment_model', 'currency', 'country_code', 'cloudbill_customer_id', 'cloudbill_billing_account_id',
            'ready_for_service', 'readiness_reason', 'readiness_changed_at', 'restricted_at', 'suspended_at', 'terminate_requested_at', 'enforcement_reason', 'onboarded_at'];
        $owner = fn (string $column) => User::query()->select($column)->whereIn('id', Member::query()->select('user_id')->whereColumn('organization_id', 'organizations.id')->where('role', Role::Owner))->limit(1);

        return parent::getEloquentQuery()->select('organizations.*')
            ->addSelect(collect($columns)->mapWithKeys(fn (string $c): array => [$c => BillingProfile::query()->select($c)->whereColumn('organization_id', 'organizations.id')->limit(1)])->all())
            ->addSelect(['owner_name' => $owner('name'), 'owner_email' => $owner('email'),
                'machines_count' => Machine::query()->selectRaw('count(*)')->whereColumn('organization_id', 'organizations.id')->whereNotIn('status', ['destroyed', 'destroying'])])
            ->withCount('members');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (Organization $record): string => self::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->label('Organization')->weight('semibold')->wrap()
                    ->description(fn (Organization $record): string => collect([$record->account_number, ucfirst((string) $record->getAttribute('customer_type'))])->filter()->join(' · '))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q->where('name', 'ilike', "%{$search}%")
                        ->orWhere('account_number', 'ilike', "%{$search}%")
                        ->orWhereIn('id', Member::query()->where('role', Role::Owner)->whereIn('user_id', User::query()->where('email', 'ilike', "%{$search}%")->select('id'))->select('organization_id')))),
                TextColumn::make('owner_name')->label('Owner')->placeholder('—')->description(fn (Organization $record): ?string => $record->getAttribute('owner_email')),
                TextColumn::make('payment_model')->label('Billing')->formatStateUsing(fn (?string $state): string => self::paymentModel($state))->placeholder('Not set up')
                    ->description(fn (Organization $record): ?string => $record->getAttribute('currency')),
                TextColumn::make('status')->label('Status')->badge()->state(fn (Organization $record): string => self::status($record))->color(fn (string $state): string => self::statusColor($state)),
                TextColumn::make('machines_count')->label('Machines')->numeric()->alignEnd()->sortable(),
                TextColumn::make('created_at')->label('Created')->dateTime('j M Y, H:i')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('ready_for_service')->label('Ready for service')
                    ->queries(true: fn (Builder $q) => $q->whereIn('id', self::profiles()->where('ready_for_service', true)),
                        false: fn (Builder $q) => $q->whereNotIn('id', self::profiles()->where('ready_for_service', true))),
                Filter::make('identity_review')->label('Identity check waiting for review')
                    ->query(fn (Builder $q) => $q->whereIn('id', self::profiles()->where('readiness_reason', 'awaiting_verification'))
                        ->whereIn('id', KycCheck::query()->where('status', 'pending')->select('organization_id'))),
                Filter::make('termination_waiting')->label('Termination waiting for staff')
                    ->query(fn (Builder $q) => $q->whereIn('id', EnforcementDirective::query()->whereIn('status', ['awaiting_staff', 'deleting'])->select('organization_id'))),
                SelectFilter::make('payment_model')->label('Payment')->options(['prepaid' => 'Prepaid wallet', 'postpaid' => 'Pay later by invoice'])
                    ->query(fn (Builder $q, array $data) => filled($data['value']) ? $q->whereIn('id', self::profiles()->where('payment_model', $data['value'])) : $q),
                SelectFilter::make('customer_type')->label('Customer type')->options(['business' => 'Business', 'individual' => 'Individual'])
                    ->query(fn (Builder $q, array $data) => filled($data['value']) ? $q->whereIn('id', self::profiles()->where('customer_type', $data['value'])) : $q),
            ])
            ->paginated([25, 50, 100]);
    }

    /** One word for where the organization stands, from what CloudBill last told us (the list's Status column and quick views). */
    public static function status(Organization $record): string
    {
        return match (true) {
            $record->closed_at !== null => 'Closed',
            $record->isClosing() => 'Closing',
            $record->getAttribute('suspended_at') !== null => 'Suspended',
            $record->getAttribute('restricted_at') !== null => 'Restricted',
            (bool) $record->getAttribute('ready_for_service') => 'Ready',
            $record->getAttribute('onboarded_at') !== null && $record->getAttribute('readiness_reason') === 'awaiting_top_up' => 'Waiting for funds',
            $record->getAttribute('onboarded_at') !== null => 'On hold',
            $record->getAttribute('cloudbill_billing_account_id') !== null => 'Setting up',
            default => 'Not set up',
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'Ready' => 'success', 'Waiting for funds', 'Restricted', 'Closing', 'On hold' => 'warning', 'Suspended' => 'danger', 'Setting up' => 'info', default => 'gray',
        };
    }

    public static function billingState(Organization $record): string
    {
        return match (true) {
            $record->getAttribute('cloudbill_billing_account_id') === null => 'Not set up',
            (bool) $record->getAttribute('ready_for_service') => 'Ready',
            $record->getAttribute('readiness_reason') === 'suspended' => 'Suspended',
            default => 'In progress',
        };
    }

    /** The strongest of what CloudBill's enforcement imposed, or null. */
    public static function enforcementState(Organization $record): ?string
    {
        return match (true) {
            $record->getAttribute('terminate_requested_at') !== null => 'Termination requested',
            $record->getAttribute('suspended_at') !== null => 'Suspended',
            $record->getAttribute('restricted_at') !== null => 'Restricted',
            default => null,
        };
    }

    /** @return Builder<BillingProfile> organization ids of billing profiles, for filters */
    private static function profiles(): Builder
    {
        return BillingProfile::query()->select('organization_id');
    }

    public static function paymentModel(?string $model): string
    {
        return match ($model) {
            'prepaid' => 'Prepaid wallet', 'postpaid' => 'Pay later by invoice', null => '—', default => $model
        };
    }

    public static function getRelations(): array
    {
        return [];   // Members is a tab of the page (OrganizationResource::infolist)
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListOrganizations::route('/'), 'view' => ViewOrganization::route('/{record}')];
    }
}
