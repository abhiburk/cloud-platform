<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Quotas\QuotaOptions;
use App\Filament\Support\CloudBillLinks;
use App\Models\Staff;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\Application\OrganizationClosure;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Application\Verification;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaOverride;
use Modules\Quotas\Domain\QuotaTier;
use Throwable;

class ViewOrganization extends ViewRecord
{
    protected static string $resource = OrganizationResource::class;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->getAttribute('name');
    }

    /** Account number, customer type, payment model, currency and owner under the name (canvas "Organization detail"). */
    public function getSubheading(): string
    {
        $o = $this->getRecord();

        return collect([$o->getAttribute('account_number'), ucfirst((string) $o->getAttribute('customer_type')), OrganizationResource::status($o instanceof Organization ? $o : new Organization),
            $o->getAttribute('currency'), $o->getAttribute('owner_name') === null ? null : 'Owner '.$o->getAttribute('owner_name')])->filter()->join(' · ');
    }

    /** @return list<Action|ActionGroup> the review and closing decisions when they are due, Open in CloudBill, the rest under More */
    protected function getHeaderActions(): array
    {
        $actions = [
            // Quotas (docs/QUOTAS.md): the organization's tier, and its own limits in place of the tier's.
            Action::make('limits')->label('Limits')->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->fillForm(fn (Quotas $quotas): array => ['tier' => $quotas->tier($this->organizationId())->id,
                    'overrides' => QuotaOverride::query()->where('organization_id', $this->organizationId())->orderBy('resource')->get()
                        ->map(fn (QuotaOverride $o): array => ['resource' => $o->resource, 'region_id' => $o->region_id, 'limit' => $o->limit, 'note' => $o->note])->all()])
                ->schema([
                    Select::make('tier')->label('Tier')->options(fn (): array => QuotaTier::query()->orderBy('sort')->pluck('name', 'id')->all())->required(),
                    Repeater::make('overrides')->label('This organization\'s own limits (in place of the tier\'s)')->columns(4)->defaultItems(0)->addActionLabel('Add a limit')
                        ->schema([
                            Select::make('resource')->options(QuotaOptions::resources())->required()->searchable(),
                            Select::make('region_id')->label('Region')->options(QuotaOptions::regions())->placeholder('All regions'),
                            TextInput::make('limit')->integer()->minValue(0)->maxValue(10000000)->required(),
                            TextInput::make('note')->maxLength(300),
                        ]),
                ])
                ->modalDescription('Lowering a limit never stops or deletes anything; it only blocks new orders.')
                ->action(function (array $data, Quotas $quotas): void {
                    $rows = array_values((array) ($data['overrides'] ?? []));
                    $keys = array_map(fn (array $r): string => $r['resource'].'|'.($r['region_id'] ?? ''), $rows);
                    if (count($keys) !== count(array_unique($keys))) {
                        Notification::make()->danger()->title('Each resource can be listed once per region')->send();

                        return;
                    }
                    DB::transaction(function () use ($data, $rows, $quotas): void {
                        $quotas->assignTier($this->organizationId(), QuotaTier::query()->whereKey((string) $data['tier'])->firstOrFail());
                        QuotaOverride::query()->where('organization_id', $this->organizationId())->delete();
                        foreach ($rows as $row) {
                            $quotas->setOverride($this->organizationId(), (string) $row['resource'], $row['region_id'] ?? null, (int) $row['limit'], ($row['note'] ?? '') !== '' ? (string) $row['note'] : null);
                        }
                    });
                    Notification::make()->success()->title('Limits saved')->send();
                }),
            // A closed organization's remaining wallet balance goes back to the payments that funded it, decided by staff;
            // its billing account then closes on its own once the wallet is empty (platform:organizations:close).
            Action::make('finalRefund')->label('Refund remaining wallet')->icon(Heroicon::OutlinedBanknotes)->color('warning')
                ->visible(fn (): bool => $this->getRecord()->getAttribute('closed_at') !== null && $this->getRecord()->getAttribute('billing_closed_at') === null)
                ->requiresConfirmation()
                ->modalDescription('The organization is closed. CloudBill refunds its whole wallet to the payments that funded it, newest first (refunds above the approval threshold wait for approval in CloudBill). The billing account closes once the wallet is empty.')
                ->action(function (OrganizationClosure $closure): void {
                    $staff = auth('staff')->user();
                    try {
                        $closure->refundWallet(Organization::query()->whereKey($this->getRecord()->getKey())->firstOrFail(), $staff instanceof Staff ? $staff->name : 'staff');
                        Notification::make()->success()->title('Refund started')->body('The billing account closes when the wallet is empty.')->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('CloudBill refused the refund')->body($exception->getMessage())->send();
                    }
                }),
            // A termination CloudBill sent (after a staff approval there): the portal stopped everything and waits for staff.
            Action::make('terminate')->label('Delete everything (termination)')->icon(Heroicon::OutlinedTrash)->color('danger')
                ->visible(fn (): bool => $this->waitingTermination() !== null)
                ->modalHeading('Delete every resource of this organization')
                ->modalDescription('CloudBill asked to terminate this account. Every machine, volume, snapshot and network is deleted, with its data; this cannot be undone. CloudBill is told once nothing is left.')
                ->schema([TextInput::make('confirm')->label(fn (): string => 'Type the organization\'s name: '.$this->getRecord()->getAttribute('name'))->required()
                    ->in(fn (): array => [(string) $this->getRecord()->getAttribute('name')])->validationMessages(['in' => 'Type the name exactly.'])])
                ->action(function (Enforcement $enforcement): void {
                    $directive = $this->waitingTermination();
                    if ($directive === null) {
                        return;
                    }
                    try {
                        $enforcement->tearDown($directive, $this->staffName());
                        Notification::make()->success()->title('Deleting everything')->body('It goes on every minute until nothing is left; CloudBill is then told.')->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('Could not start')->body($exception->getMessage())->send();
                    }
                }),
            Action::make('keepOrganization')->label('Keep the organization')->icon(Heroicon::OutlinedShieldCheck)
                ->visible(fn (): bool => $this->waitingTermination() !== null)
                ->modalDescription('Declines CloudBill\'s termination (CloudBill is told it was rejected). The machines it stopped start again, unless a suspension of CloudBill\'s own still holds.')
                ->schema([Textarea::make('note')->label('Why (sent to CloudBill)')->required()->maxLength(500)])
                ->action(function (array $data, Enforcement $enforcement): void {
                    $directive = $this->waitingTermination();
                    if ($directive !== null) {
                        $enforcement->keep($directive, $this->staffName(), (string) $data['note']);
                        Notification::make()->success()->title('Termination declined')->send();
                    }
                    $this->record = OrganizationResource::getEloquentQuery()->whereKey($this->getRecord()->getKey())->firstOrFail();
                }),
            $this->reviewAction('approveIdentity', 'verified'),
            $this->reviewAction('rejectIdentity', 'rejected'),
            // Webhooks keep the status current; this asks CloudBill directly (e.g. after a missed webhook).
            Action::make('refreshReadiness')->label('Refresh from CloudBill')->icon(Heroicon::OutlinedArrowPath)
                ->visible(fn (): bool => $this->getRecord()->getAttribute('cloudbill_billing_account_id') !== null)
                ->action(function (Readiness $readiness): void {
                    $profile = BillingProfile::query()->where('organization_id', $this->getRecord()->getKey())->first();
                    try {
                        $profile = $profile === null ? null : $readiness->refresh($profile);
                        Notification::make()->success()->title($profile?->ready_for_service ? 'Ready for service' : 'Not ready: '.($profile->readiness_reason ?? 'unknown'))->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('CloudBill could not be reached')->body('Try again in a minute.')->send();
                    }
                    $this->record = OrganizationResource::getEloquentQuery()->whereKey($this->getRecord()->getKey())->firstOrFail();
                }),
        ];
        $named = static fn (string $name): Action => collect($actions)->first(fn (Action $a): bool => $a->getName() === $name) ?? throw new LogicException("No action {$name}");

        return [
            $named('approveIdentity'), $named('rejectIdentity'), $named('keepOrganization'), $named('terminate'), $named('finalRefund'),
            Action::make('openCloudBill')->label('Open in CloudBill')->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                ->url(fn (): string => CloudBillLinks::customer($this->getRecord()->getAttribute('cloudbill_customer_id')), shouldOpenInNewTab: true),
            ActionGroup::make([$named('limits'), $named('refreshReadiness')])->label('More')->icon(Heroicon::OutlinedEllipsisHorizontal)->button()->color('gray'),
        ];
    }

    /**
     * Decides an identity check waiting for manual review; CloudBill gets the result and the customer an email.
     *
     * @param  'verified'|'rejected'  $status
     */
    private function reviewAction(string $name, string $status): Action
    {
        $approve = $status === 'verified';

        return Action::make($name)->label($approve ? 'Approve identity check' : 'Reject identity check')
            ->icon($approve ? Heroicon::OutlinedCheckBadge : Heroicon::OutlinedXCircle)->color($approve ? 'success' : 'danger')
            ->visible(fn (): bool => $this->pendingCheck() !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => 'Method: '.($this->pendingCheck()->method ?? '').' · provider reference '.($this->pendingCheck()->provider_reference ?? '—').'. The customer is emailed the result.')
            ->schema($approve ? [] : [Textarea::make('note')->label('Reason shown to the customer')->required()->maxLength(300)])
            ->action(function (array $data, Verification $verification) use ($status, $approve): void {
                $check = $this->pendingCheck();
                $staff = auth('staff')->user();
                if ($check === null || ! $staff instanceof Staff) {
                    return;
                }
                try {
                    $verification->review($check, $status, $approve ? null : (string) $data['note'], $staff);
                    Notification::make()->success()->title($approve ? 'Identity check approved' : 'Identity check rejected')->body('The customer has been emailed.')->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('CloudBill could not be reached')->body('Nothing was changed. Try again in a minute.')->send();
                }
                $this->record = OrganizationResource::getEloquentQuery()->whereKey($this->getRecord()->getKey())->firstOrFail();
            });
    }

    private function organizationId(): string
    {
        return (string) $this->getRecord()->getKey();
    }

    private function waitingTermination(): ?EnforcementDirective
    {
        return EnforcementDirective::query()->where('organization_id', $this->getRecord()->getKey())->where('action', 'terminate')->where('status', 'awaiting_staff')->first();
    }

    private function staffName(): string
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff->name : 'staff';
    }

    private function pendingCheck(): ?KycCheck
    {
        $latest = KycCheck::query()->where('organization_id', $this->getRecord()->getKey())->latest()->first();

        return $latest?->status === 'pending' ? $latest : null;
    }
}
