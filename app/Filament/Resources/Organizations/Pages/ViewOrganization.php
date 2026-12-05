<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\ProfileRecordPage;
use App\Filament\Resources\Quotas\QuotaOptions;
use App\Filament\Support\CloudBillLinks;
use App\Filament\Support\Money;
use App\Filament\Widgets\OrganizationBillingTable;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Billing\Application\Balance;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\Application\OrganizationClosure;
use Modules\Billing\Application\Prices;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Application\Verification;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Compute\Domain\Machine;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Network\Domain\Network;
use Modules\Organizations\Application\Impersonation;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaOverride;
use Modules\Quotas\Domain\QuotaTier;
use Modules\Storage\Domain\Volume;
use Modules\Support\Domain\Ticket;
use Throwable;

/** Everything about one organization (CloudBill's profile layout): the card on the left, its records in tabs. */
class ViewOrganization extends ProfileRecordPage
{
    protected static string $resource = OrganizationResource::class;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->getAttribute('name');
    }

    /** @return list<array{0: string, 1: string, 2?: int|null}> */
    protected function tabs(): array
    {
        $id = $this->organizationId();
        $count = static fn (string $model, ?string $gone = null): int => $model::query()->where('organization_id', $id)->when($gone !== null, fn ($q) => $q->whereNull($gone))->count();

        return [
            ['organization.machines', 'Machines', $count(Machine::class, 'destroyed_at')],
            ['organization.volumes', 'Volumes', $count(Volume::class, 'removed_at')],
            ['organization.networks', 'Networks', $count(Network::class, 'removed_at')],
            ['organization.kubernetes', 'Kubernetes', KubernetesCluster::query()->where('organization_id', $id)->where('status', '!=', 'deleted')->count()],
            ['organization.members', 'Members', $count(Member::class)],
            ['organization.addons', 'Add-ons'],
            ['organization.services', 'Services'],
            ['organization.one_time', 'One-time'],
            ['organization.tickets', 'Tickets', $count(Ticket::class)],
            // From CloudBill, read when the tab opens (docs/ADMIN_PLAN.md §7.4).
            ['organization.spend', 'This month', null, OrganizationBillingTable::class],
            ['organization.invoices', 'Invoices', null, OrganizationBillingTable::class],
            ['organization.activity', 'Activity'],
        ];
    }

    /** @return array<string, mixed> */
    protected function card(): array
    {
        $o = $this->getRecord();
        $org = $o instanceof Organization ? $o : throw new LogicException('Not an organization.');
        $status = OrganizationResource::status($org);
        $tone = match (OrganizationResource::statusColor($status)) {
            'success' => 'success', 'danger' => 'danger', 'warning' => 'warning', default => null
        };
        $kyc = KycCheck::query()->where('organization_id', $org->id)->latest()->first();
        $quotas = app(Quotas::class);
        $enforced = OrganizationResource::enforcementState($org);
        $directives = EnforcementDirective::query()->where('organization_id', $org->id)->latest('received_at')->limit(5)->get();
        $at = static fn (mixed $v): string => $v === null ? '—' : CarbonImmutable::parse($v)->timezone(config()->string('app.timezone'))->format('j M Y, H:i');

        return [
            'initials' => self::initials($org->name), 'title' => $org->name,
            'subtitle' => $org->getAttribute('owner_name') === null ? null : 'Owner: '.$org->getAttribute('owner_name'),
            'chips' => array_values(array_filter([[$org->account_number ?? '—', null], $org->getAttribute('customer_type') ? [ucfirst((string) $org->getAttribute('customer_type')), null] : null, [$status, $tone]])),
            'sections' => array_values(array_filter([
                ['title' => 'Contact', 'items' => [
                    ['heroicon-o-user', (string) ($org->getAttribute('owner_name') ?? '—')], ['heroicon-o-envelope', (string) ($org->getAttribute('owner_email') ?? '—')],
                    ['heroicon-o-map-pin', (string) ($org->getAttribute('country_code') ?? '—')],
                ]],
                ['title' => 'Billing', 'kv' => [
                    ['Payment', OrganizationResource::paymentModel($org->getAttribute('payment_model'))],
                    [$org->getAttribute('payment_model') === 'postpaid' ? 'Credit left' : 'Wallet', $this->balance()],
                    // Its one price book in CloudBill (ADR-0065): it can buy only what that book prices. Changed in CloudBill.
                    ['Price book', $this->priceBook()],
                    ['Identity check', $kyc === null ? '—' : ucfirst($kyc->status).' · '.$kyc->method],
                    ['CloudBill status', str_replace('_', ' ', (string) ($org->getAttribute('readiness_reason') ?? ($org->getAttribute('ready_for_service') ? 'ready' : '—')))],
                ]],
                ['title' => 'Resources', 'stats' => [
                    [Machine::query()->where('organization_id', $org->id)->whereNull('destroyed_at')->count(), 'Machines'],
                    [Volume::query()->where('organization_id', $org->id)->whereNull('removed_at')->count(), 'Volumes'],
                ], 'kv' => [['Quota tier', $quotas->tier($org->id)->name]],
                    // Use against limits: the tier's, or the organization's own (override); per region where one is set.
                    'tags' => array_map(fn (array $r): string => "{$r['label']}: {$r['used']} of ".($r['limit'] ?? 'no limit').($r['source'] === 'override' ? ' (own limit)' : '')
                        .implode('', array_map(fn (array $g): string => " · {$g['region']}: {$g['used']} of {$g['limit']}", $r['regions'])), $quotas->usage($org->id))],
                $enforced === null && $directives->isEmpty() ? null : ['title' => 'Enforcement (CloudBill)', 'kv' => [
                    ['State', $enforced ?? 'Not enforced'], ['Because', (string) ($org->getAttribute('enforcement_reason') ?? '—')],
                    ['Since', $at(collect([$org->getAttribute('restricted_at'), $org->getAttribute('suspended_at'), $org->getAttribute('terminate_requested_at')])->filter()->first())],
                    ['Stopped machines', Machine::query()->where('organization_id', $org->id)->where('stopped_for_enforcement', true)->pluck('name')->join(', ') ?: 'None'],
                ], 'tags' => $directives->map(fn (EnforcementDirective $d): string => $d->received_at->format('j M, H:i').' · '.str_replace('_', ' ', $d->action).' · '.str_replace('_', ' ', $d->status).($d->message !== null ? " · {$d->message}" : ''))->all()],
                ['title' => 'CloudBill', 'kv' => [
                    ['Customer', (string) ($org->getAttribute('cloudbill_customer_id') ?? 'Not set up')],
                    ['Billing account', (string) ($org->getAttribute('cloudbill_billing_account_id') ?? '—')],
                ]],
            ])),
            'foot' => ['Created '.$at($org->created_at), match (true) {
                $org->closed_at !== null => 'Closed '.$at($org->closed_at),
                $org->isClosing() => 'Closes '.$at($org->close_after),
                default => 'Open',
            }],
        ];
    }

    /** The wallet (prepaid) or credit left (postpaid), the one billing figure worth a CloudBill call here. */
    private function balance(): string
    {
        $profile = BillingProfile::query()->where('organization_id', $this->organizationId())->first();
        if ($profile?->cloudbill_billing_account_id === null) {
            return '—';
        }
        try {
            $b = app(Balance::class)->of($profile);
        } catch (Throwable $exception) {
            report($exception);

            return 'Not available';
        }
        $money = $b['payment_model'] === 'postpaid' ? ($b['credit']['available'] ?? null) : ($b['wallet']['available'] ?? null);

        return is_array($money) ? Money::format($money['amount'] ?? null, (string) ($money['currency'] ?? '')) : '—';
    }

    /** "List prices · default", "Enterprise"; "—" before billing is set up. */
    private function priceBook(): string
    {
        $profile = BillingProfile::query()->where('organization_id', $this->organizationId())->first();
        try {
            $book = $profile === null ? null : app(Prices::class)->bookOf($profile);
        } catch (Throwable $exception) {
            report($exception);

            return 'Not available';
        }

        return $book === null ? '—' : $book['name'].($book['is_default'] ? ' · default' : '');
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
            // Support: see the portal as one of the organization's people (recorded with a reason; their security and money stay theirs).
            Action::make('signInAs')->label('Sign in as customer')->icon(Heroicon::OutlinedArrowRightEndOnRectangle)->color('gray')
                ->visible(fn (): bool => $this->getRecord()->getAttribute('closed_at') === null)
                ->modalDescription('Opens the customer portal as this person, with a banner saying so. Their password, security, payments and people stay out of reach, and the session is recorded.')
                ->schema([
                    Select::make('user_id')->label('Sign in as')->required()->default(fn (): ?string => Member::query()->where('organization_id', $this->organizationId())->where('role', 'owner')->value('user_id'))
                        ->options(fn (): array => Member::query()->with('user')->where('organization_id', $this->organizationId())->get()
                            ->mapWithKeys(fn (Member $m): array => [$m->user_id => $m->user->name.' · '.$m->user->email.' · '.ucfirst($m->role->value)])->all()),
                    Textarea::make('reason')->label('Why (recorded)')->required()->maxLength(500)->placeholder('e.g. Ticket T-1042: checking what they see on the machine page'),
                ])
                ->action(function (array $data, Impersonation $impersonation): void {
                    $staff = auth('staff')->user();
                    $record = $this->getRecord();
                    if ($staff instanceof Staff && $record instanceof Organization) {
                        $impersonation->start(request(), $staff, $record, (string) $data['user_id'], (string) $data['reason']);
                        $this->redirect(rtrim(config()->string('app.frontend_url'), '/').'/');
                    }
                }),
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
