<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations;

use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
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
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;

/**
 * Customer organizations with their CloudBill status, read-only. The billing columns come from the Billing module's
 * billing_profiles table (joined here, in the admin layer, so the Organizations module stays unaware of billing).
 * Prices, balances and invoices live in CloudBill's own admin.
 */
class OrganizationResource extends Resource
{
    protected static ?string $model = Organization::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        $columns = ['customer_type', 'payment_model', 'currency', 'country_code', 'cloudbill_customer_id', 'cloudbill_billing_account_id',
            'ready_for_service', 'readiness_reason', 'readiness_changed_at', 'restricted_at', 'suspended_at', 'terminate_requested_at', 'enforcement_reason'];

        return parent::getEloquentQuery()->select('organizations.*')
            ->addSelect(collect($columns)->mapWithKeys(fn (string $c): array => [$c => BillingProfile::query()->select($c)->whereColumn('organization_id', 'organizations.id')->limit(1)])->all())
            ->withCount('members');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->weight('semibold'),
                TextColumn::make('members_count')->label('Members'),
                TextColumn::make('billing')->label('Billing')->badge()->state(fn (Organization $record): string => self::billingState($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Ready' => 'success', 'Not set up' => 'gray', 'Suspended' => 'danger', default => 'warning'
                    }),
                TextColumn::make('enforcement')->label('Enforcement')->badge()->state(fn (Organization $record): ?string => self::enforcementState($record))
                    ->color(fn (string $state): string => $state === 'Restricted' ? 'warning' : 'danger')->placeholder('—'),
                TextColumn::make('payment_model')->label('Model')->formatStateUsing(fn (?string $state): string => self::model($state))->placeholder('—'),
                TextColumn::make('country_code')->label('Country')->placeholder('—'),
                TextColumn::make('created_at')->label('Created')->dateTime('j M Y')->sortable(),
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
                Filter::make('enforced')->label('Restricted or suspended')
                    ->query(fn (Builder $q) => $q->whereIn('id', self::profiles()->where(fn (Builder $p) => $p->whereNotNull('restricted_at')->orWhereNotNull('suspended_at')))),
                SelectFilter::make('payment_model')->options(['prepaid' => 'Prepaid wallet', 'postpaid' => 'Pay later by invoice'])
                    ->query(fn (Builder $q, array $data) => filled($data['value']) ? $q->whereIn('id', self::profiles()->where('payment_model', $data['value'])) : $q),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('Organization')->columns(2)->schema([
                TextEntry::make('name'),
                TextEntry::make('id')->label('ID')->fontFamily('mono')->copyable(),
                TextEntry::make('created_at')->label('Created')->dateTime('j M Y, H:i'),
                // Closing: asked for (closes after the grace period), closed, and the billing account closed (after any refund).
                TextEntry::make('closing')->label('Closing')->badge()->state(fn (Organization $record): string => match (true) {
                    $record->closed_at !== null && $record->billing_closed_at === null => 'Closed: wallet refund pending',
                    $record->closed_at !== null => 'Closed on '.$record->closed_at->format('j M Y'),
                    $record->isClosing() => 'Closes on '.$record->close_after?->format('j M Y'),
                    default => 'Open',
                })->color(fn (string $state): string => str_starts_with($state, 'Open') ? 'gray' : (str_contains($state, 'pending') ? 'warning' : 'danger')),
                TextEntry::make('members_count')->label('Members'),
                TextEntry::make('tier')->label('Quota tier')->badge()->state(fn (Organization $record): string => app(Quotas::class)->tier($record->id)->name),
            ]),
            Section::make('Billing (CloudBill)')->columns(2)->schema([
                TextEntry::make('billing')->label('Status')->badge()->state(fn (Organization $record): string => self::billingState($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Ready' => 'success', 'Not set up' => 'gray', 'Suspended' => 'danger', default => 'warning'
                    }),
                TextEntry::make('readiness_reason')->label('CloudBill reason')->placeholder('—')->fontFamily('mono'),
                TextEntry::make('payment_model')->label('Payment model')->formatStateUsing(fn (?string $state): string => self::model($state))->placeholder('—'),
                TextEntry::make('customer_type')->label('Customer type')->placeholder('—'),
                TextEntry::make('currency')->placeholder('—'),
                TextEntry::make('country_code')->label('Country')->placeholder('—'),
                TextEntry::make('kyc')->label('Identity check')->placeholder('—')
                    ->state(fn (Organization $record): ?string => ($kyc = KycCheck::query()->where('organization_id', $record->id)->latest()->first()) === null ? null : ucfirst($kyc->status).' · '.$kyc->method),
                TextEntry::make('readiness_changed_at')->label('Status changed')->dateTime('j M Y, H:i')->placeholder('—'),
                TextEntry::make('cloudbill_customer_id')->label('CloudBill customer')->fontFamily('mono')->copyable()->placeholder('—'),
                TextEntry::make('cloudbill_billing_account_id')->label('CloudBill billing account')->fontFamily('mono')->copyable()->placeholder('—'),
                IconEntry::make('ready_for_service')->label('Can create resources')->boolean(),
            ]),
            // Use against limits (Quotas): the tier's, or the organization's own (override); per region where one is set.
            Section::make('Limits')->columnSpanFull()->schema([
                TextEntry::make('quota_usage')->hiddenLabel()->listWithLineBreaks()
                    ->state(fn (Organization $record): array => array_map(fn (array $r): string => "{$r['label']}: {$r['used']} of ".($r['limit'] ?? 'no limit')
                        .($r['source'] === 'override' ? ' (own limit)' : '')
                        .implode('', array_map(fn (array $g): string => " · {$g['region']}: {$g['used']} of {$g['limit']}", $r['regions'])), app(Quotas::class)->usage($record->id))),
            ]),
            // What CloudBill's enforcement asked of the portal and how it was carried out (CUSTOMER_PLAN "Enforcement").
            Section::make('Enforcement (CloudBill)')->columnSpanFull()->columns(3)->schema([
                TextEntry::make('enforcement')->label('State')->badge()->state(fn (Organization $record): string => self::enforcementState($record) ?? 'Not enforced')
                    ->color(fn (string $state): string => match ($state) {
                        'Not enforced' => 'success', 'Restricted' => 'warning', default => 'danger'
                    }),
                TextEntry::make('enforcement_reason')->label('Because')->fontFamily('mono')->placeholder('—'),
                TextEntry::make('enforced_since')->label('Since')->placeholder('—')
                    ->state(fn (Organization $record): ?string => collect([$record->getAttribute('restricted_at'), $record->getAttribute('suspended_at'), $record->getAttribute('terminate_requested_at')])
                        ->filter()->map(fn ($at): string => CarbonImmutable::parse($at)->format('j M Y, H:i'))->first()),
                TextEntry::make('stopped_machines')->label('Machines the suspension stopped')->placeholder('None')->columnSpanFull()
                    ->state(fn (Organization $record): ?string => Machine::query()->where('organization_id', $record->id)->where('stopped_for_enforcement', true)->pluck('name')->join(', ') ?: null),
                TextEntry::make('directives')->label('Requests from CloudBill (latest first)')->placeholder('None')->columnSpanFull()->listWithLineBreaks()
                    ->state(fn (Organization $record): array => EnforcementDirective::query()->where('organization_id', $record->id)->latest('received_at')->limit(10)->get()
                        ->map(fn (EnforcementDirective $d): string => $d->received_at->format('j M Y, H:i').' · '.str_replace('_', ' ', $d->action).' · '.str_replace('_', ' ', $d->status)
                            .($d->message !== null ? " · {$d->message}" : ''))->all()),
            ]),
        ]);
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

    private static function model(?string $model): string
    {
        return match ($model) {
            'prepaid' => 'Prepaid wallet', 'postpaid' => 'Pay later by invoice', null => '—', default => $model
        };
    }

    public static function getRelations(): array
    {
        return [MembersRelationManager::class];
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
