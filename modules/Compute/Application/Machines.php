<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Coupons;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Billing\Application\Terms;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineSchedule;
use Modules\Compute\Domain\MachineStatus;
use Modules\Compute\Domain\SshKey;
use Modules\Compute\Events\MachineDeployed;
use Modules\Compute\Events\MachineDestroyed;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Marketplace\Application\Apps;
use Modules\Network\Application\Networks;
use Modules\Network\Application\PublicIps;
use Modules\Network\Application\SecurityGroups;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Volume;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Machines from order to destruction. The provider does the work as asynchronous jobs; refresh() settles a finished
 * job (called when a machine is read, and every minute by platform:machines:sync, so no worker is required).
 *
 * Billing (docs/MACHINES.md): a machine is registered with CloudBill once it first runs, so a failed deploy costs
 * nothing; it stays billed while stopped and is terminated in CloudBill when it is destroyed. It is billed hourly or
 * for a fixed term (monthly / yearly, charged in advance); its public IPv4 and its image's licence are resources of
 * their own that follow the term. CloudBill calls are retried by the sync until they succeed; their event ids make
 * retries safe.
 */
final readonly class Machines
{
    /** Scheduled billing changes happen this long before the term renews, so the next term is never charged. */
    public const int SWITCH_LEAD_MINUTES = 15;

    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Networks $networks, private Commitments $commitments, private Coupons $coupons, private Quotas $quotas, private Apps $apps, private MachineAddons $addons, private PublicIps $publicIps) {}

    /**
     * @param  array{name: string, region_id: string, image_id: string, size_id: string, cpu?: int|null, memory_gb?: int|null, ssh_key_id: string|null, public_ipv4: bool, billing_cycle: string, paid_monthly?: bool, network_id: string|null, shared_network_type_id?: string|null, boot_disk_gb?: int|null, volumes?: list<int>, project_id: string, app_id?: string|null, addons?: list<string>, security_group_ids?: list<string>}  $input
     * @return array{0: Machine, 1: string|null} the machine, and the Windows Administrator password (shown once, never stored)
     */
    public function create(Organization $organization, User $user, array $input): array
    {
        $cycle = BillingCycle::tryFrom($input['billing_cycle']) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        $paidMonthly = Commitments::paidMonthly($cycle, $input['paid_monthly'] ?? false);
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        // An offered image, or the organization's own template or ISO (docs/IMAGES.md), of the project the machine goes in.
        $image = Image::query()->usableBy($organization->id)->with('licence')->find($input['image_id']);
        if ($image !== null && $image->isPrivate() && $image->project_id !== $input['project_id']) {
            throw ValidationException::withMessages(['image_id' => 'Your template or ISO belongs to another project: make the machine there.']);
        }
        // The image's template in this region (docs/ADMIN_PLAN.md S3c).
        $template = $image?->offeringIn($region->id) ?? throw ValidationException::withMessages(['image_id' => 'This image is not offered in the chosen region.']);
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        // The plan's compute offering in this region (docs/ADMIN_PLAN.md S3a): not mapped here, not offered here.
        $offering = $size->offeringIn($region->id) ?? throw ValidationException::withMessages(['size_id' => "{$size->name} is not available in {$region->name}. Choose another size."]);
        if ($image->kind === 'iso' && $size->disk_gb > 0) {
            throw ValidationException::withMessages(['size_id' => 'A machine from an ISO installs onto an empty boot disk: choose a size without a disk of its own.']);
        }
        if ($size->disk_gb > 0 && $image->min_disk_gb > $size->disk_gb) {
            throw ValidationException::withMessages(['size_id' => "{$image->name} needs at least {$image->min_disk_gb} GB of disk; choose a larger size."]);
        }
        // A custom plan: the customer's vCPU and memory, within its limits (docs/CUSTOM_COMPUTE.md).
        [$cpu, $memoryMb] = self::chosenSize($size, $input['cpu'] ?? null, $input['memory_gb'] ?? null);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        [$price, $ipPrice, $licencePrice, $memoryPrice] = $this->references($size, $image, $input['public_ipv4'], $cycle, $profile, $cpu, $memoryMb);
        // Sizes without a disk take a boot disk of the customer's size, billed like a volume (docs/COMPUTE_AND_DISK_PRICING.md).
        $bootGb = $size->disk_gb > 0 ? null : self::bootDiskGb($image, $input['boot_disk_gb'] ?? null);
        $volumes = $input['volumes'] ?? [];
        $diskPrices = array_map(fn (int $gb): PriceReference => $this->diskPrice($profile, $gb, $cycle, $region->id), $bootGb === null ? $volumes : [$bootGb, ...$volumes]);
        $bootPrice = $bootGb === null ? null : $diskPrices[0];
        // A marketplace app: checked against what is ordered; its script runs on first boot (docs/MARKETPLACE.md).
        [$app, $appVersion] = ($input['app_id'] ?? null) === null ? [null, null] : $this->apps->forMachine($input['app_id'], $image, $cpu, $memoryMb, $size->disk_gb, $bootGb, $input['public_ipv4']);
        // Every machine joins a network (CloudStack advanced zone): the one chosen, or the region's default one.
        $network = $input['network_id'] === null ? null : (Network::query()->where('organization_id', $organization->id)->where('project_id', $input['project_id'])->where('region_id', $region->id)
            ->whereIn('status', ['allocated', 'implemented'])->find($input['network_id']) ?? throw ValidationException::withMessages(['network_id' => 'Choose one of this project\'s networks in this region.']));
        // Or a shared network staff created in the cloud (docs/NETWORKING.md): the project's record of it, made on first use.
        if ($network === null && ($input['shared_network_type_id'] ?? null) !== null) {
            $network = $this->networks->sharedFor($organization, $user, $region, $input['shared_network_type_id'], $input['project_id']);
        }
        // L2 networks have no router, shared ones address machines themselves: no public IPv4 from us on either.
        if ($network !== null && in_array($network->kind, ['l2', 'shared', 'vpc_tier'], true) && $input['public_ipv4']) {
            throw ValidationException::withMessages(['public_ipv4' => match ($network->kind) {
                'l2' => 'A machine on an L2 network has no router to give it a public IPv4.',
                'shared' => 'A shared network gives its machines their addresses: no public IPv4 is added.',
                default => 'Public IPs on VPC tiers come with network ACLs (not yet): order it without a public IPv4.',
            }]);
        }
        // The organization's keys and the project's own.
        $key = $input['ssh_key_id'] === null ? null : (SshKey::query()->where('organization_id', $organization->id)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $input['project_id']))->find($input['ssh_key_id'])
            ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of the SSH keys of this project or the whole organization.']));
        // How one signs in is the template's (staff's settings, else its OS family's): a password set now, or an SSH key.
        if ($key !== null && $image->kind === 'iso') {
            throw ValidationException::withMessages(['ssh_key_id' => 'A machine from an ISO is installed from its console: no SSH key is set.']);
        }
        if ($key === null && ! $image->passwordEnabled() && $image->kind !== 'iso') {
            throw ValidationException::withMessages(['ssh_key_id' => "Choose an SSH key: it is how you sign in as {$image->defaultUsername()}."]);
        }
        if ($key !== null && $image->sshKeyMethod() === 'none') {
            throw ValidationException::withMessages(['ssh_key_id' => 'This image signs in with a password, not an SSH key.']);
        }
        // A network this machine will implement (new, or never used) starts billing with it: part of the order.
        $networkPrice = $network === null ? $this->networks->defaultPrice($organization, $region, $cycle, $input['project_id'])
            : ($network->status === NetworkStatus::Allocated ? PriceReference::fromArray($network->price_reference) : null);
        // Add-ons (docs/ADDONS.md): priced with the machine, billed from when they work.
        $addons = $this->addons->price($profile, $input['addons'] ?? [], $image->os_family, $cpu, $bootGb ?? $size->disk_gb, $cycle, $paidMonthly);
        $ordered = array_values(array_filter([$price, $memoryPrice, $ipPrice, $licencePrice, $networkPrice, ...$diskPrices, ...array_column($addons, 1)]));
        $paidMonthly ? $this->ordering->checkPaidMonthly($profile, $ordered) : $this->ordering->check($profile, $ordered, $cycle->isHourly() ? null : $cycle->unit());
        $network ??= $this->networks->defaultFor($organization, $user, $region, $cycle, $input['project_id'], $paidMonthly);
        // Security groups, on a network with them: the project's, in the cloud account or project the machine goes in.
        $groups = null;
        if (($input['security_group_ids'] ?? []) !== []) {
            if (! SecurityGroups::on($network)) {
                throw ValidationException::withMessages(['security_group_ids' => 'This network has no security groups: use its firewall or network ACL.']);
            }
            $groups = app(SecurityGroups::class)->choose($organization->id, $input['project_id'], $region->id, $input['security_group_ids'],
                $network->kind === 'shared' ? $this->connections->accountOf($region->id, 'virtual_machines', $organization->id) : $network->provider_account,
                $network->kind === 'shared' ? $this->connections->projectOf($region->id, 'virtual_machines', $input['project_id']) : $network->provider_project);
        }

        $machine = DB::transaction(function () use ($organization, $user, $input, $region, $image, $size, $cpu, $memoryMb, $price, $memoryPrice, $ipPrice, $licencePrice, $key, $cycle, $paidMonthly, $network, $bootGb, $bootPrice, $volumes, $app, $appVersion, $addons, $groups): Machine {
            // One order at a time per organization, so two at once cannot pass the limits together.
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            // Limits (docs/QUOTAS.md): the project's, the organization's in total and in the region.
            $this->quotas->check($organization->id, $input['project_id'], $region->id,
                ['compute.machines' => 1, 'compute.vcpus' => $cpu, 'compute.memory_gb' => ComputeQuotas::memoryGb($memoryMb)], 'size_id');
            if (Machine::query()->where('organization_id', $organization->id)->where('project_id', $input['project_id'])->where('name', $input['name'])
                ->whereNotIn('status', ['destroyed', 'failed'])->exists()) {
                throw ValidationException::withMessages(['name' => 'This project already has a machine with this name.']);
            }
            // Boot disks and volumes share the storage limit.
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['storage.disk_gb' => ($bootGb ?? 0) + array_sum($volumes), 'storage.volumes' => count($volumes)], 'boot_disk_gb');
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['network.public_ipv4' => $input['public_ipv4'] ? 1 : 0], 'public_ipv4');
            $machine = Machine::query()->create([
                'cpu' => $cpu, 'memory_mb' => $memoryMb, 'memory_price_reference' => $memoryPrice === null ? null : Machine::store($memoryPrice), 'organization_id' => $organization->id, 'project_id' => $input['project_id'], 'name' => $input['name'], 'region_id' => $region->id, 'image_id' => $image->id, 'size_id' => $size->id,
                'ssh_key_id' => $key?->id, 'ssh_key_name' => $key?->name, 'public_ipv4' => $input['public_ipv4'], 'billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'network_id' => $network->id,
                'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
                'licence_price_reference' => $licencePrice === null ? null : Machine::store($licencePrice), 'licence_name' => $image->licence?->name,
                'boot_disk_gb' => $bootGb, 'boot_disk_price_reference' => $bootPrice === null ? null : Machine::store($bootPrice), 'extra_volumes' => $volumes ?: null,
                'status' => MachineStatus::Provisioning, 'pending_operation' => 'deploy', 'created_by' => $user->id,
                'marketplace_app_id' => $app?->id, 'marketplace_app_version' => $appVersion?->version,
            ]);
            $this->log($machine, 'create', 'requested', null, $user);
            $this->addons->attach($machine, $addons, $user);
            if ($groups !== null) {
                $machine->securityGroups()->sync($groups->pluck('id')->all());
            }

            return $machine;
        });

        $password = $image->passwordEnabled() ? Str::password(20, symbols: false) : null;
        // The key goes as the cloud's key pair, or in the startup script for templates that take it that way.
        $byScript = $key !== null && $image->sshKeyMethod() === 'user_data';
        $userData = UserData::combine([$byScript ? UserData::sshKey($image->defaultUsername(), $key->public_key) : null,
            $appVersion === null ? null : Apps::fill($appVersion->script, ['machine_name' => $machine->name, 'hostname' => $machine->name,
                'username' => $image->defaultUsername(), 'organization' => $organization->name])]);
        // Deployed after the response: a new network (and the organization's cloud account or project) may be made first,
        // which can take a while. The order shows as a task until then.
        $networkId = $network->id;
        $groupIds = $groups === null ? [] : array_values(array_map('strval', $groups->pluck('provider_group_id')->all()));
        Background::run(function () use ($machine, $networkId, $region, $template, $offering, $key, $byScript, $password, $bootGb, $userData, $groupIds, $image): void {
            try {
                $network = $this->networks->provision($networkId);
                for ($wait = 0; $network->isProvisioning() && $wait < 30; $wait++) {   // another order is making it
                    sleep(2);
                    $network->refresh();
                }
                if ($network->isProvisioning() || $network->status === NetworkStatus::Deleted) {
                    throw new ProviderError("Its network {$network->name} could not be made".($network->failure_message ? ": {$network->failure_message}" : '.'));
                }
                // The machine goes in its network's account (CloudStack keeps them together); shared networks take any account.
                $cloud = $network->kind === 'shared' ? $this->connections->forOrganization($region->id, 'virtual_machines', $machine->organization_id, $machine->project_id)
                    : $this->connections->forOwner($region->id, 'virtual_machines', $machine->organization_id, $network->provider_account, $network->provider_project);
                $job = $cloud->deployVirtualMachine(new DeployVirtualMachine($machine->name, $region->provider_zone_id, $template->offering_id,
                    $offering->offering_id, $byScript ? null : $key?->public_key, $machine->public_ipv4, $password, $network->provider_network_id, $bootGb, $userData,
                    $offering->isCustom() ? $machine->cpu : null, $offering->isCustom() ? $machine->memory_mb : null, $groupIds,
                    // From an ISO: it boots from it onto an empty boot disk of the region's custom-size disk offering.
                    $image->kind === 'iso' ? Extra::storageClass(null, $region->id)->offeringIn($region->id)?->offering_id : null,
                    $image->kind === 'iso' ? ($image->hypervisor ?? $this->connections->forRegion($region->id)->zoneHypervisor($region->provider_zone_id)) : null));
                $machine->forceFill(['provider_vm_id' => $job->virtualMachineId, 'provider_job_id' => $job->id,
                    'provider_account' => $network->kind === 'shared' ? $this->connections->accountOf($region->id, 'virtual_machines', $machine->organization_id) : $network->provider_account,
                    'provider_project' => $network->kind === 'shared' ? $this->connections->projectOf($region->id, 'virtual_machines', $machine->project_id) : $network->provider_project])->save();
            } catch (Throwable $error) {
                if (! $error instanceof ProviderError) {
                    report($error);
                }
                $machine->forceFill(['status' => MachineStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
                $this->log($machine, 'create', 'failed', $error->getMessage());
            }
        });

        return [$machine, $password];
    }

    /**
     * CloudBill's total for one period of a choice (hourly: about a month, 730 h; fixed term: one month or year) and,
     * for a prepaid fixed term, whether the wallet covers it.
     *
     * @param  list<int>  $volumes  extra volumes' sizes
     * @param  list<string>  $addons  add-on codes
     * @return array{total: array{amount: string, currency: string}|null, wallet_covers: bool|null, instalments?: array{first: array{amount: string, currency: string}, total: array{amount: string, currency: string}, count: int, now: array{amount: string, currency: string}}|null, coupon?: array<string, mixed>, total_after_coupon?: array{amount: string, currency: string}}
     */
    public function estimate(Organization $organization, Size $size, ?Image $image, bool $publicIpv4, BillingCycle $cycle, ?Network $network = null, ?Region $region = null,
        ?int $bootDiskGb = null, array $volumes = [], ?string $projectId = null, bool $paidMonthly = false, ?string $coupon = null, array $addons = [], bool $joinsShared = false,
        ?int $cpu = null, ?int $memoryGb = null): array
    {
        [$cpu, $memoryMb] = self::chosenSize($size, $cpu, $memoryGb);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($profile === null || ! $profile->isSetUp()) {
            return ['total' => null, 'wallet_covers' => null];
        }
        $references = array_values(array_filter($this->references($size, $image, $publicIpv4, $cycle, $profile, $cpu, $memoryMb)));
        foreach ([...($size->disk_gb > 0 || $bootDiskGb === null ? [] : [$bootDiskGb]), ...$volumes] as $gb) {
            $references[] = $this->diskPrice($profile, $gb, $cycle, $region?->id);
        }
        // The network's price joins when this machine would implement it (a new default network, or one never used).
        // A shared network is free to join; a network without a price (an unbilled VPC tier) adds nothing.
        $networkPrice = $joinsShared ? null : ($network !== null ? ($network->status === NetworkStatus::Allocated && $network->price_reference !== null ? PriceReference::fromArray($network->price_reference) : null)
            : ($region === null || $projectId === null ? null : $this->networks->defaultPrice($organization, $region, $cycle, $projectId)));
        if ($networkPrice !== null) {
            $references[] = $networkPrice;
        }
        if ($addons !== [] && $image !== null) {
            $references = [...$references, ...array_column($this->addons->price($profile, $addons, $image->os_family, $cpu, $size->disk_gb > 0 ? $size->disk_gb : ($bootDiskGb ?? 0), $cycle, Commitments::paidMonthly($cycle, $paidMonthly)), 1)];
        }
        $total = $this->ordering->total($profile, $references);
        if (Commitments::paidMonthly($cycle, $paidMonthly)) {
            $instalments = $this->ordering->paidMonthly($profile, $references);
            $withCoupon = $this->coupons->estimatePart($profile, $coupon, $references, $total, $instalments);

            return ['total' => $total, 'wallet_covers' => $profile->payment_model === 'prepaid' ? $this->ordering->covers($profile, $instalments['now']) : null, 'instalments' => $instalments, ...$withCoupon];
        }
        $withCoupon = $this->coupons->estimatePart($profile, $coupon, $references, $total);

        return ['total' => $total, 'wallet_covers' => $cycle->isHourly() || $profile->payment_model !== 'prepaid' ? null : $this->ordering->covers($profile, $total), ...$withCoupon];
    }

    /**
     * Moves a running or stopped machine to another billing cycle, in CloudBill too (prorated; unused time credited).
     * A machine paid monthly for a year leaves it only when the year ends (`$termEnd`, the scheduled switch).
     */
    public function changeBillingCycle(Machine $machine, string $to, ?User $user, bool $paidMonthly = false, bool $termEnd = false): Machine
    {
        $cycle = BillingCycle::tryFrom($to) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        $paidMonthly = Commitments::paidMonthly($cycle, $paidMonthly);
        $machine = $this->refresh($machine);
        if ($machine->pending_billing_change !== null) {
            throw new ConflictHttpException('A change of billing is still being finished. Try again in a minute.');
        }
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->billed_at === null) {
            throw new ConflictHttpException('Billing can be changed once the machine is running or stopped.');
        }
        if ($machine->billing_cycle === $cycle->value && $machine->paid_monthly === $paidMonthly) {
            return $machine;
        }
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        if ($machine->paid_monthly && ! $termEnd && ($until = $this->committedUntil($machine, $profile)) !== null) {
            throw new ConflictHttpException("This machine is paid monthly over its term, until {$until->toFormattedDayDateString()}: change its billing when that term ends.");
        }
        $machine->loadMissing(['size', 'image.licence']);
        [$price, $ipPrice, $licencePrice, $memoryPrice] = $this->references($machine->size, $machine->image, $machine->public_ipv4, $cycle, $profile, $machine->cpu, $machine->memory_mb);
        $ordered = array_values(array_filter([$price, $memoryPrice, $ipPrice, $licencePrice]));
        $paidMonthly ? $this->ordering->checkPaidMonthly($profile, $ordered) : $this->ordering->check($profile, $ordered, $cycle->isHourly() ? null : $cycle->unit());

        $machine->forceFill(['pending_billing_change' => ['billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'version' => $machine->billing_version + 1, 'at' => now()->toIso8601ZuluString(),
            'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
            'licence_price_reference' => $licencePrice === null ? null : Machine::store($licencePrice), 'memory_price_reference' => $memoryPrice === null ? null : Machine::store($memoryPrice)]])->save();
        $this->log($machine, 'billing', 'requested', $paidMonthly ? "{$cycle->label()}, paid monthly" : $cycle->label(), $user);
        if (! $this->finishBillingChange($machine)) {
            throw new ConflictHttpException('CloudBill could not be reached. The change is saved and finishes automatically within a few minutes.');
        }

        return $machine;
    }

    /**
     * Schedules a change of billing for the end of the machine's fixed term (e.g. to hourly), so the term is used in full
     * and the next one is never charged. Made `SWITCH_LEAD_MINUTES` before it renews by `platform:machines:billing-switches`;
     * a later "now" change or cancelling clears it.
     */
    public function scheduleBillingSwitch(Machine $machine, string $to, User $user): Machine
    {
        $cycle = BillingCycle::tryFrom($to) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        if ($machine->billing_cycle === BillingCycle::HOURLY) {
            throw ValidationException::withMessages(['timing' => 'This machine is billed hourly: there is no term to wait for.']);
        }
        if ($cycle->value === $machine->billing_cycle) {
            return $this->cancelBillingSwitch($machine, $user);
        }
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        $term = collect(app(Terms::class)->of($profile))->firstWhere('key', "machine:{$machine->id}");
        // Paid monthly for a year: the switch waits for the year's end (not a monthly part's renewal).
        $end = is_array($term) ? ($term['commitment']['term']['end'] ?? $term['renews_at'] ?? null) : null;
        $renews = is_string($end) ? CarbonImmutable::parse($end) : null;
        if ($renews === null) {
            throw new ConflictHttpException('CloudBill has no term to renew for this machine. Change billing now instead.');
        }
        $at = $renews->subMinutes(self::SWITCH_LEAD_MINUTES);
        $machine->forceFill(['billing_switch_to' => $cycle->value, 'billing_switch_at' => $at->isPast() ? now() : $at])->save();
        $this->log($machine, 'billing', 'scheduled', "{$cycle->label()} from the end of the term ({$renews->toFormattedDayDateString()})", $user);

        return $machine;
    }

    public function cancelBillingSwitch(Machine $machine, User $user): Machine
    {
        if ($machine->billing_switch_to !== null) {
            $machine->forceFill(['billing_switch_to' => null, 'billing_switch_at' => null])->save();
            $this->log($machine, 'billing', 'cancelled', 'The scheduled change of billing', $user);
        }

        return $machine;
    }

    /** Makes the scheduled changes that are due; one that fails stays scheduled and is tried again next time. */
    public function runBillingSwitches(): int
    {
        $done = 0;
        foreach (Machine::query()->whereNotNull('billing_switch_to')->where('billing_switch_at', '<=', now())->limit(200)->get() as $machine) {
            if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)) {
                $machine->forceFill(['billing_switch_to' => null, 'billing_switch_at' => null])->save();

                continue;
            }
            try {
                $this->changeBillingCycle($machine, (string) $machine->billing_switch_to, null, termEnd: true);
                $machine->forceFill(['billing_switch_to' => null, 'billing_switch_at' => null])->save();
                $done++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $done;
    }

    /**
     * Moves a stopped machine to another size, bigger or smaller (CloudStack scaleVirtualMachine): CPU and memory only,
     * its disks stay. Machines whose old size included the disk keep their size. CloudBill follows once it is done.
     */
    public function resize(Machine $machine, string $sizeId, ?User $user, ?int $cpu = null, ?int $memoryGb = null): Machine
    {
        $machine = $this->refresh($machine);
        if ($machine->boot_disk_gb === null) {
            throw new ConflictHttpException('This machine\'s size includes its disk, so it keeps that size. Create a new machine to use another one.');
        }
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null) {
            throw new ConflictHttpException('Stop the machine first: its size changes while it is stopped.');
        }
        if ($machine->pending_billing_change !== null) {
            throw new ConflictHttpException('A change of billing is still being finished. Try again in a minute.');
        }
        $machine->loadMissing(['size', 'image.licence']);
        $size = Size::query()->offered()->find($sizeId);
        if ($size === null || $size->disk_gb > 0) {
            throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        }
        [$cpu, $memoryMb] = self::chosenSize($size, $cpu, $memoryGb);
        if ($size->id === $machine->size_id && $cpu === $machine->cpu && $memoryMb === $machine->memory_mb) {
            return $machine;
        }
        $offering = $size->offeringIn($machine->region_id) ?? throw ValidationException::withMessages(['size_id' => "{$size->name} is not available in this machine's region."]);
        $this->quotas->check($machine->organization_id, $machine->project_id, $machine->region_id, ['compute.vcpus' => $cpu - $machine->cpu,
            'compute.memory_gb' => ComputeQuotas::memoryGb($memoryMb) - ComputeQuotas::memoryGb($machine->memory_mb)], 'size_id');
        $cycle = BillingCycle::from($machine->billing_cycle);
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        [$price, $ipPrice, $licencePrice, $memoryPrice] = $this->references($size, $machine->image, $machine->public_ipv4, $cycle, $profile, $cpu, $memoryMb);
        if ($machine->paid_monthly) {
            $this->checkCommittedResize($machine, $profile, $price);
            $this->ordering->checkPaidMonthly($profile, array_values(array_filter([$price, $memoryPrice, $ipPrice, $licencePrice])));
        } elseif (! $cycle->isHourly()) {
            $this->ordering->check($profile, array_values(array_filter([$price, $memoryPrice, $ipPrice, $licencePrice])), $cycle->unit());
        }
        try {
            $job = $this->connections->forRegion($machine->region_id)->scaleVirtualMachine((string) $machine->provider_vm_id, $offering->offering_id, $offering->isCustom() ? $cpu : null, $offering->isCustom() ? $memoryMb : null);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['status' => MachineStatus::Resizing, 'pending_operation' => 'resize', 'provider_job_id' => $job->id, 'resize_to_size_id' => $size->id,
            'resize_to_cpu' => $cpu, 'resize_to_memory_mb' => $memoryMb, 'failure_message' => null])->save();
        $this->log($machine, 'resize', 'requested', "{$machine->size->name} → {$size->name}", $user);

        return $machine;
    }

    /** start | stop | reboot | destroy, from the states that allow it. */
    /**
     * Sets a new password for the default user on a stopped machine whose template supports it; it applies when the
     * machine next starts. Returns the password, shown once and never stored (as at create).
     */
    public function resetPassword(Machine $machine, User $user): string
    {
        $machine = $this->refresh($machine)->loadMissing('image');
        if (! $machine->image->passwordReset()) {
            throw new ConflictHttpException('This machine\'s image can\'t reset its password; sign in with your SSH key.');
        }
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('Stop the machine first: the new password applies when it next starts.');
        }
        $password = Str::password(20, symbols: false);
        try {
            $job = $this->connections->forRegion($machine->region_id)->resetPassword($machine->provider_vm_id, $password);
        } catch (ProviderError $error) {
            $this->log($machine, 'reset_password', 'failed', $error->getMessage(), $user);
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['pending_operation' => 'reset_password', 'provider_job_id' => $job->id, 'failure_message' => null])->save();
        $this->log($machine, 'reset_password', 'requested', null, $user);

        return $password;
    }

    public function act(Machine $machine, string $action, ?User $user): Machine
    {
        // Its state as the cloud has it now (it may have been started or stopped outside the portal).
        $machine = $this->followState($this->refresh($machine), 0);
        if (($action === 'start' && $machine->status === MachineStatus::Running) || (in_array($action, ['stop', 'force_stop'], true) && $machine->status === MachineStatus::Stopped)) {
            return $machine;   // already so: nothing to ask the cloud
        }
        if ($machine->pending_operation !== null && ! $machine->status->isBusy()) {
            throw new ConflictHttpException('The machine is still finishing a change. Try again in a moment.');
        }
        $allowed = match ($action) {
            'start' => [MachineStatus::Stopped],
            'stop', 'force_stop', 'reboot' => [MachineStatus::Running],
            'destroy' => [MachineStatus::Running, MachineStatus::Stopped],
            default => [],
        };
        if (! in_array($machine->status, $allowed, true) || $machine->provider_vm_id === null) {
            throw new ConflictHttpException("This machine is {$machine->status->value}; it cannot {$action} now.");
        }
        if ($action === 'destroy' && $machine->backup_status !== null) {
            throw new ConflictHttpException('Turn its backups off first (its backups are deleted with them).');
        }
        try {
            $job = match ($action) {
                'start' => $this->connections->forRegion($machine->region_id)->startVirtualMachine($machine->provider_vm_id),
                'stop' => $this->connections->forRegion($machine->region_id)->stopVirtualMachine($machine->provider_vm_id),
                'force_stop' => $this->connections->forRegion($machine->region_id)->stopVirtualMachine($machine->provider_vm_id, true),
                'reboot' => $this->connections->forRegion($machine->region_id)->rebootVirtualMachine($machine->provider_vm_id),
                default => $this->connections->forRegion($machine->region_id)->destroyVirtualMachine($machine->provider_vm_id),
            };
        } catch (ProviderError $error) {
            $this->log($machine, $action, 'failed', $error->getMessage(), $user);
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['status' => match ($action) {
            'start' => MachineStatus::Starting, 'stop', 'force_stop' => MachineStatus::Stopping, 'reboot' => MachineStatus::Rebooting, default => MachineStatus::Destroying,
        }, 'pending_operation' => $action === 'force_stop' ? 'stop' : $action, 'provider_job_id' => $job->id, 'failure_message' => null])->save();
        $this->log($machine, $action, 'requested', null, $user);

        return $machine;
    }

    /** Settles a finished provider job, then finishes any CloudBill call still open. Safe to call at any time. */
    /**
     * The cloud no longer has it (platform:cloud:reconcile): destroyed as if deleted there, so its billing ends and its
     * disks and IPs let go.
     */
    public function markGone(Machine $machine): Machine
    {
        $machine->forceFill(['status' => MachineStatus::Destroyed, 'pending_operation' => null, 'provider_job_id' => null, 'destroyed_at' => now(), 'public_ip' => null,
            'missing_since' => null, 'failure_message' => 'It no longer exists in the cloud.'])->save();
        MachineDestroyed::dispatch($machine->id);
        $this->publicIps->releaseForMachine($machine->id);

        return $this->refresh($machine);
    }

    /**
     * Follows a machine started or stopped outside the portal (in the cloud's console, or by a schedule there): its
     * status becomes the cloud's, with an activity entry. Idle machines only; at most every $seconds.
     */
    public function followState(Machine $machine, int $seconds = 30): Machine
    {
        if ($machine->pending_operation !== null || $machine->provider_vm_id === null || ! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)
            || ($machine->state_checked_at !== null && $machine->state_checked_at->gt(now()->subSeconds($seconds)))) {
            return $machine;
        }
        $state = $this->connections->forRegion($machine->region_id)->virtualMachine($machine->provider_vm_id)?->state;
        $now = match ($state) {
            'Running' => MachineStatus::Running, 'Stopped' => MachineStatus::Stopped, default => null
        };
        $changed = $now !== null && $now !== $machine->status;
        $machine->forceFill(['state_checked_at' => now(), ...($changed ? ['status' => $now, 'failure_message' => null,
            ...($now === MachineStatus::Running ? ['running_since' => $machine->running_since ?? now()] : [])] : [])])->save();
        if ($changed) {
            $bySchedule = MachineSchedule::query()->where('machine_id', $machine->id)->where('enabled', true)->exists();
            MachineEvent::record($machine->id, $now === MachineStatus::Running ? 'start' : 'stop', 'succeeded', $bySchedule ? 'By a schedule, or outside the portal' : 'Outside the portal (in the cloud)', '');
        }

        return $machine;
    }

    public function refresh(Machine $machine): Machine
    {
        // Never deployed (its process stopped first): it fails rather than wait for ever.
        if ($machine->pending_operation === 'deploy' && $machine->provider_job_id === null && $machine->provider_vm_id === null
            && $machine->created_at->lt(now()->subMinutes(Networks::PROVISION_MINUTES))) {
            $machine->forceFill(['status' => MachineStatus::Failed, 'pending_operation' => null, 'failure_message' => 'It could not be made in the cloud. Try again.'])->save();
        }
        if ($machine->provider_job_id !== null && $machine->pending_operation !== null) {
            $job = $this->connections->forRegion($machine->region_id)->job($machine->provider_job_id);
            if ($job->isFinished()) {
                $machine = DB::transaction(function () use ($machine, $job): Machine {
                    $locked = Machine::query()->whereKey($machine->id)->lockForUpdate()->firstOrFail();
                    if ($locked->provider_job_id === $job->id && $locked->pending_operation !== null) {
                        $this->apply($locked, $job);
                    }

                    return $locked;
                });
            }
        }
        // Its public IP on the way (acquired → static NAT → sign-in port open).
        if ($machine->public_ipv4 && $machine->public_ip === null && $machine->status === MachineStatus::Running && ($ip = $this->publicIps->ofMachine($machine->id)) !== null) {
            $this->publicIps->settle($ip);
            $machine->refresh();
        }
        if ($machine->iso_job_id !== null) {
            $machine = app(MachineIsos::class)->settle($machine);
        }
        if ($machine->backup_job_id !== null) {
            $machine = app(MachineBackups::class)->settle($machine);
        }
        $this->syncBilling($machine);
        $this->addons->syncMachine($machine);
        if ($machine->pending_billing_change !== null && $machine->status !== MachineStatus::Destroyed) {
            $this->finishBillingChange($machine);
        }

        return $machine;
    }

    /**
     * The prices of a choice: the machine at the cycle, its public IPv4 and its image's licence following it (a per-vCPU
     * licence at the size's vCPUs). Each option takes its first price CloudBill can quote for this account
     * (Extra::candidates: same cycle as the machine, else the monthly term).
     *
     * A custom plan (docs/CUSTOM_COMPUTE.md): its vCPU price × the vCPUs, and its memory price × the GB (the 4th).
     *
     * @return array{0: PriceReference, 1: PriceReference|null, 2: PriceReference|null, 3: PriceReference|null}
     */
    private function references(Size $size, ?Image $image, bool $publicIpv4, BillingCycle $cycle, BillingProfile $profile, ?int $cpu = null, ?int $memoryMb = null): array
    {
        $cpu ??= $size->cpu;
        $notOffered = "{$size->name} is not offered {$cycle->label()}. Choose another billing option.";
        $price = $this->ordering->offered($profile, $size->is_custom ? $size->reference($cycle)?->times($cpu) : $size->reference($cycle), 'billing_cycle', $notOffered);
        $memoryPrice = $size->is_custom ? $this->ordering->offered($profile, $size->memoryReference($cycle)?->times(ComputeQuotas::memoryGb($memoryMb ?? $size->memory_mb)), 'billing_cycle', $notOffered) : null;
        $ipPrice = null;
        if ($publicIpv4) {
            $ipPrice = $this->option(Extra::offered(Extra::PUBLIC_IPV4), $cycle, $cpu, $profile) ?? throw ValidationException::withMessages(['public_ipv4' => 'Public IPv4 addresses are not offered right now.']);
        }
        $licencePrice = null;
        if ($image?->licence_extra_id !== null) {
            $licence = $image->licence;
            $licencePrice = ($licence?->is_enabled ? $this->option($licence, $cycle, $cpu, $profile) : null) ?? throw ValidationException::withMessages(['image_id' => "{$image->name} needs a licence that is not offered right now."]);
        }

        return [$price, $ipPrice, $licencePrice, $memoryPrice];
    }

    /**
     * The vCPU and memory (MB) of a machine on this plan: a fixed plan's own; on a custom plan the customer's choice,
     * within its limits (docs/CUSTOM_COMPUTE.md).
     *
     * @return array{0: int, 1: int}
     *
     * @throws ValidationException
     */
    public static function chosenSize(Size $size, ?int $cpu, ?int $memoryGb): array
    {
        if (! $size->is_custom) {
            return [$size->cpu, $size->memory_mb];
        }
        if ($cpu === null || $memoryGb === null) {
            throw ValidationException::withMessages(['cpu' => "Choose the vCPU and memory for {$size->name}."]);
        }
        $problem = $size->customProblem($cpu, $memoryGb);
        if ($problem !== null) {
            throw ValidationException::withMessages([str_contains($problem, 'vCPU.') && ! str_contains($problem, 'per vCPU') ? 'cpu' : 'memory_gb' => $problem]);
        }

        return [$cpu, $memoryGb * 1024];
    }

    /** The boot disk asked for, within the image's minimum (and the platform's) and the largest volume. */
    private static function bootDiskGb(Image $image, ?int $asked): int
    {
        $min = max($image->min_disk_gb, config()->integer('platform.compute.min_boot_disk_gb'));
        if ($asked === null || $asked < $min || $asked > Volumes::MAX_GB) {
            throw ValidationException::withMessages(['boot_disk_gb' => "Choose a boot disk from {$min} to ".Volumes::MAX_GB.' GB.']);
        }

        return $asked;
    }

    /**
     * A disk's price on the machine's billing cycle: the region's first storage class (no region yet: the first class).
     * shortcut: boot disks and volumes ordered with a machine use the region's first class; a class per disk there
     * (CloudStack's overridediskofferingid for the boot disk) when customers ask for it.
     */
    private function diskPrice(BillingProfile $profile, int $gb, BillingCycle $cycle, ?string $regionId): PriceReference
    {
        $storage = $regionId === null ? Extra::query()->where('kind', Extra::VOLUME)->where('is_enabled', true)->orderBy('sort')->first() : Extra::storageClass(null, $regionId, 'boot_disk_gb');

        return ($storage === null ? null : $this->ordering->first($profile, $storage->candidates($cycle, $gb)))
            ?? throw ValidationException::withMessages(['boot_disk_gb' => "Disks are not offered {$cycle->label()} right now."]);
    }

    private function option(?Extra $extra, BillingCycle $cycle, int $vcpus, BillingProfile $profile): ?PriceReference
    {
        return $extra === null ? null : $this->ordering->first($profile, $extra->candidates($cycle, $vcpus));
    }

    private function apply(Machine $machine, AsyncJob $job): void
    {
        $operation = (string) $machine->pending_operation;
        $ok = $job->status === 'succeeded';
        $vm = $machine->provider_vm_id === null ? null : $this->connections->forRegion($machine->region_id)->virtualMachine($machine->provider_vm_id);
        $already = ! $ok && (($operation === 'start' && $vm?->state === 'Running') || ($operation === 'stop' && $vm?->state === 'Stopped'));
        $changes = ['pending_operation' => null, 'failure_message' => $ok || $already ? null : mb_substr((string) $job->error, 0, 500)];
        $changes['status'] = match (true) {
            $operation === 'deploy' => $ok ? MachineStatus::Running : MachineStatus::Failed,
            $operation === 'destroy' => $ok ? MachineStatus::Destroyed : ($vm?->state === 'Stopped' ? MachineStatus::Stopped : MachineStatus::Running),
            // A failed start or stop (it was already so, changed outside the portal): whatever the cloud says it is now.
            $operation === 'stop' => $ok || $vm?->state === 'Stopped' ? MachineStatus::Stopped : MachineStatus::Running,
            $operation === 'start' => $ok || $vm?->state === 'Running' ? MachineStatus::Running : MachineStatus::Stopped,
            $operation === 'resize', $operation === 'reset_password', $operation === 'reset_ssh_key', $operation === 'set_affinity' => MachineStatus::Stopped,
            $operation === 'reinstall', in_array($operation, ['add_nic', 'remove_nic', 'default_nic'], true) => $vm?->state === 'Stopped' ? MachineStatus::Stopped : MachineStatus::Running,
            default => MachineStatus::Running,
        };
        if ($operation === 'deploy' && $ok) {
            $changes += ['running_since' => now(), 'public_ip' => $vm?->publicIp, 'private_ip' => $vm?->privateIp];
        }
        if ($operation === 'destroy' && $ok) {
            $changes += ['destroyed_at' => now(), 'public_ip' => null];
        }
        if ($operation === 'reset_ssh_key') {
            $key = $ok && $machine->pending_ssh_key_id !== null ? SshKey::query()->find($machine->pending_ssh_key_id) : null;
            $changes += ['pending_ssh_key_id' => null, ...($key === null ? [] : ['ssh_key_id' => $key->id, 'ssh_key_name' => $key->name])];
        }
        $machine->forceFill($changes)->save();
        if ($operation === 'destroy' && $ok) {
            MachineDestroyed::dispatch($machine->id);
            $this->publicIps->releaseForMachine($machine->id);
        }
        if ($operation === 'deploy' && $ok) {
            MachineDeployed::dispatch($machine->id, $vm?->rootVolumeId);
        }
        if ($operation === 'resize') {
            $this->finishResize($machine, $ok);
        }
        if ($operation === 'reinstall') {
            $this->finishReinstall($machine, $ok);
        }
        if ($operation === 'set_affinity') {
            if ($ok) {
                $machine->affinityGroups()->sync($machine->pending_affinity ?? []);
            }
            $machine->forceFill(['pending_affinity' => null])->save();
        }
        if (in_array($operation, ['add_nic', 'remove_nic', 'default_nic'], true)) {
            $pending = $machine->pending_nic;
            $machine->forceFill(['pending_nic' => null, ...($ok && $operation === 'default_nic' && ($pending['network_id'] ?? null) !== null ? ['network_id' => $pending['network_id']] : [])])->save();
            // A network's first machine implements it (its router and billing start).
            $joined = $ok && $operation === 'add_nic' && ($pending['network_id'] ?? null) !== null ? Network::query()->find($pending['network_id']) : null;
            if ($joined !== null) {
                $this->networks->refresh($joined);
            }
        }
        // The first machine implements its network (router, outbound address): bill the network from now.
        $network = $operation === 'deploy' && $ok && $machine->network_id !== null ? Network::query()->whereKey($machine->network_id)->first() : null;
        if ($network !== null) {
            $this->networks->refresh($network);
        }
        // Its public IPv4: an IP on its network pointed at it, the sign-in port open (docs/NETWORKING.md, N2).
        if ($network !== null && $machine->public_ipv4 && $network->kind === 'isolated' && $machine->provider_vm_id !== null) {
            $this->publicIps->forMachine($machine->organization_id, $network, $machine->id, $machine->provider_vm_id, $machine->image->os_family === 'windows' ? 3389 : 22);
        }
        if ($operation !== 'reinstall' || ! $ok) {   // a finished reinstall says which image it is now (finishReinstall)
            $this->log($machine, $operation === 'deploy' ? 'create' : $operation, $ok ? 'succeeded' : 'failed', $ok ? null : $job->error);
        }

        if ($operation === 'deploy' && ! $ok && $machine->provider_vm_id !== null) {
            // Free what the failed machine holds (its address); it was never billed.
            try {
                $this->connections->forRegion($machine->region_id)->destroyVirtualMachine($machine->provider_vm_id);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** @return list<array{0: string, 1: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}}> */
    private static function resources(Machine $machine): array
    {
        return array_values(array_filter([
            ['compute.instance', $machine->price_reference],
            $machine->memory_price_reference === null ? null : ['compute.memory', $machine->memory_price_reference],
            $machine->ip_price_reference === null ? null : ['network.ip_address', $machine->ip_price_reference],
            $machine->licence_price_reference === null ? null : ['license.os', $machine->licence_price_reference],
        ]));
    }

    /** Registers a machine that has run, and terminates a destroyed one, in CloudBill; retried until it works. */
    private function syncBilling(Machine $machine): void
    {
        $runningSince = $machine->running_since;
        $needsRegistration = $machine->billed_at === null;
        $needsTermination = $machine->status === MachineStatus::Destroyed && $machine->billed_at !== null && $machine->billing_ended_at === null;
        if (($runningSince === null || ! $needsRegistration) && ! $needsTermination) {
            return;
        }
        try {
            if ($needsRegistration && $runningSince !== null) {
                $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
                $machine->loadMissing(['region', 'size']);
                $names = ['compute.instance' => $machine->name, 'compute.memory' => "{$machine->name} memory", 'network.ip_address' => "{$machine->name} public IPv4", 'license.os' => "{$machine->name} ".($machine->licence_name ?? 'licence')];
                foreach (self::resources($machine) as [$type, $reference]) {
                    $this->billing->register($profile, $type, $machine->id, $reference['offering'], $names[$type], $runningSince,
                        [...($type === 'compute.instance' ? ['region' => $machine->region->code, 'size' => $machine->size->code, 'vcpu' => (string) $machine->cpu, 'memory_mb' => (string) $machine->memory_mb] : []),
                            'project_id' => $machine->project_id, 'project' => (string) $machine->project->name], $reference['billing_cycle'], $reference['quantity'] ?? '1',
                        $this->commitments->forReference($machine->paid_monthly, $reference));
                }
                $machine->forceFill(['billed_at' => now()])->save();
            }
            if ($machine->status === MachineStatus::Destroyed && $machine->billed_at !== null && $machine->billing_ended_at === null) {
                $at = $machine->destroyed_at ?? now();
                foreach (self::resources($machine) as [$type]) {
                    $this->billing->terminate($type, $machine->id, $at);
                }
                $machine->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:machines:sync tries again
        }
    }

    /**
     * Sends CloudBill the events of a saved billing change (same event ids and time on every attempt, so a retry
     * replays). Returns whether it is done. A refusal from CloudBill drops the change and keeps the old billing.
     */
    /** The licence an image would bill on this machine (its size and cycle), or null when it needs none. */
    public function licenceFor(Machine $machine, Image $image): ?PriceReference
    {
        $machine->loadMissing('size');
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();

        return $this->references($machine->size, $image->loadMissing('licence'), false, BillingCycle::from($machine->billing_cycle), $profile, $machine->cpu, $machine->memory_mb)[2];
    }

    /**
     * The new image is on the machine: it becomes the machine's, and its licence's billing follows from now (a licence
     * starts, ends or changes). A failed CloudBill call is reported and in the activity (rare: the reinstall checked the
     * price first).
     */
    private function finishReinstall(Machine $machine, bool $ok): void
    {
        $image = $machine->reinstall_image_id === null ? null : Image::query()->with('licence')->find($machine->reinstall_image_id);
        $machine->forceFill(['reinstall_image_id' => null])->save();
        if (! $ok || $image === null) {
            return;
        }
        $old = $machine->licence_price_reference;
        try {
            $new = $this->licenceFor($machine, $image);
        } catch (Throwable $exception) {
            report($exception);
            $new = null;
        }
        $machine->forceFill(['image_id' => $image->id, 'licence_name' => $image->licence?->name, 'licence_price_reference' => $new === null ? null : Machine::store($new)])->save();
        $machine->unsetRelation('image');
        $this->log($machine, 'reinstall', 'succeeded', "Now {$image->name}");
        if ($machine->billed_at === null || $machine->billing_ended_at !== null) {
            return;   // not billed yet (or any more): registration takes the new licence as it is
        }
        try {
            $now = now();
            $reference = $machine->licence_price_reference;
            if ($old === null && $reference !== null) {
                $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
                $this->billing->register($profile, 'license.os', $machine->id, $reference['offering'], "{$machine->name} ".($machine->licence_name ?? 'licence'), $now,
                    ['project_id' => $machine->project_id, 'project' => (string) $machine->project->name], $reference['billing_cycle'], $reference['quantity'] ?? '1');
            } elseif ($old !== null && $reference === null) {
                $this->billing->terminate('license.os', $machine->id, $now);
            } elseif ($reference !== null && ($old['offering'] !== $reference['offering'] || ($old['quantity'] ?? '1') !== ($reference['quantity'] ?? '1'))) {
                $this->billing->change('license.os', $machine->id, "reinstall:license.os:{$machine->id}:{$now->getTimestamp()}", $now, $reference['offering'], $reference['billing_cycle'],
                    ($old['quantity'] ?? '1') !== ($reference['quantity'] ?? '1') ? ($reference['quantity'] ?? '1') : null);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->log($machine, 'billing', 'failed', 'CloudBill was not told about the licence change: '.$exception->getMessage());
        }
    }

    /** The new size is in place: the machine's prices follow, and CloudBill is told (retried by the sync until it agrees). */
    private function finishResize(Machine $machine, bool $ok): void
    {
        $to = $machine->resize_to_size_id === null ? null : Size::query()->find($machine->resize_to_size_id);
        [$cpu, $memoryMb] = [$machine->resize_to_cpu ?? $to?->cpu, $machine->resize_to_memory_mb ?? $to?->memory_mb];
        $machine->forceFill(['resize_to_size_id' => null, 'resize_to_cpu' => null, 'resize_to_memory_mb' => null])->save();
        if (! $ok || $to === null || $cpu === null || $memoryMb === null) {
            return;
        }
        $machine->loadMissing('image.licence');
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        [$price, $ipPrice, $licencePrice, $memoryPrice] = $this->references($to, $machine->image, $machine->public_ipv4, BillingCycle::from($machine->billing_cycle), $profile, $cpu, $memoryMb);
        $machine->forceFill(['size_id' => $to->id, 'cpu' => $cpu, 'memory_mb' => $memoryMb, 'pending_billing_change' => ['billing_cycle' => $machine->billing_cycle, 'paid_monthly' => $machine->paid_monthly, 'version' => $machine->billing_version + 1,
            'at' => now()->toIso8601ZuluString(), 'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
            'licence_price_reference' => $licencePrice === null ? null : Machine::store($licencePrice), 'memory_price_reference' => $memoryPrice === null ? null : Machine::store($memoryPrice)]])->save();
        $machine->unsetRelation('size');
        try {
            $this->finishBillingChange($machine);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function finishBillingChange(Machine $machine): bool
    {
        $change = $machine->pending_billing_change;
        if ($change === null) {
            return true;
        }
        $at = CarbonImmutable::parse($change['at']);
        $old = ['compute.instance' => $machine->price_reference, 'network.ip_address' => $machine->ip_price_reference, 'license.os' => $machine->licence_price_reference,
            'compute.memory' => $machine->memory_price_reference];
        $new = ['compute.instance' => $change['price_reference'], 'network.ip_address' => $change['ip_price_reference'], 'license.os' => $change['licence_price_reference'],
            'compute.memory' => $change['memory_price_reference'] ?? null];
        $paid = (bool) ($change['paid_monthly'] ?? false);
        try {
            foreach ($new as $type => $reference) {
                // A custom plan's memory starts (resized onto a custom plan) or ends (off it) with the change.
                if ($type === 'compute.memory' && $machine->billed_at !== null && ($reference === null) !== ($old[$type] === null)) {
                    if ($reference !== null) {
                        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
                        $this->billing->register($profile, $type, $machine->id, $reference['offering'], "{$machine->name} memory", $at,
                            ['project_id' => $machine->project_id, 'project' => (string) $machine->project->name], $reference['billing_cycle'], $reference['quantity'] ?? '1',
                            $this->commitments->forReference($paid, $reference));
                    } else {
                        $this->billing->terminate($type, $machine->id, $at);
                    }

                    continue;
                }
                if ($reference === null || $old[$type] === null) {
                    continue;
                }
                $offering = $reference['offering'] !== $old[$type]['offering'] ? $reference['offering'] : null;
                $cycle = PriceReference::cycleOf($reference) !== PriceReference::cycleOf($old[$type]) ? PriceReference::cycleOf($reference) : null;
                // A resize changes quantities too (a licence per vCPU).
                $quantity = ($reference['quantity'] ?? '1') !== ($old[$type]['quantity'] ?? '1') ? ($reference['quantity'] ?? '1') : null;
                // Paying monthly starts or ends (a code, or ''); a resize leaves it (null): the commitment carries on in CloudBill.
                $wasCommitted = $this->commitments->forReference($machine->paid_monthly, $old[$type]) !== null;
                $committed = $this->commitments->forReference($paid, $reference);
                $commitment = $wasCommitted === ($committed !== null) && ($committed === null || $cycle === null) ? null : ($committed ?? '');
                if ($offering !== null || $cycle !== null || $quantity !== null || $commitment !== null) {
                    // An offering move into a fixed term names the cycle too (the term's price has several).
                    $this->billing->change($type, $machine->id, "billing:{$type}:{$machine->id}:{$change['version']}", $at, $offering, $cycle ?? $reference['billing_cycle'], $quantity, $commitment);
                }
            }
        } catch (CloudBillException $exception) {
            if ($exception->isTransient()) {
                report($exception);

                return false;
            }
            $machine->forceFill(['pending_billing_change' => null])->save();
            $this->log($machine, 'billing', 'failed', 'CloudBill refused the change: '.$exception->getMessage());
            throw ValidationException::withMessages(['billing_cycle' => 'This billing option can\'t be used for this machine right now.']);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
        $label = BillingCycle::from($change['billing_cycle'])->label().($paid ? ', paid monthly' : '');
        $machine->forceFill(['billing_cycle' => $change['billing_cycle'], 'paid_monthly' => $paid, 'billing_version' => $change['version'], 'pending_billing_change' => null,
            'price_reference' => $change['price_reference'], 'ip_price_reference' => $change['ip_price_reference'], 'licence_price_reference' => $change['licence_price_reference'],
            'memory_price_reference' => $change['memory_price_reference'] ?? null])->save();
        $this->log($machine, 'billing', 'succeeded', $label);
        // Its add-ons follow (another cycle, a resize's vCPUs).
        try {
            $this->addons->follow($machine);
        } catch (Throwable $exception) {
            report($exception);
        }
        // Its boot disk is billed like the machine (a failure is reported; the disk keeps its billing until changed).
        $boot = Volume::query()->where('machine_id', $machine->id)->where('kind', 'boot')->whereNotIn('status', ['deleted', 'failed'])->first();
        if ($boot !== null) {
            try {
                app(Volumes::class)->changeBilling($boot, $change['billing_cycle'], $paid, 'now', withMachine: true);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return true;
    }

    /**
     * What resizing to a size would do to a year paid monthly, from CloudBill's preview (nothing changes): bigger or
     * smaller, whether it can happen now under the commitment's rule, and the machine's instalment and year total before
     * and after. Not committed: `committed` false.
     *
     * @return array<string, mixed>
     */
    public function resizePreview(Machine $machine, string $sizeId): array
    {
        $size = Size::query()->offered()->find($sizeId) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        $term = $machine->paid_monthly ? collect(app(Terms::class)->of($profile))->firstWhere('key', "machine:{$machine->id}") : null;
        $part = null;
        foreach (is_array($term) && is_array($term['parts'] ?? null) ? $term['parts'] : [] as $p) {
            $part = is_array($p) && ($p['part'] ?? null) === 'machine' ? $p : $part;
        }
        $commitment = is_array($part) ? ($part['commitment'] ?? null) : null;
        if (! is_array($commitment)) {
            return ['committed' => false];
        }
        $to = $size->reference(BillingCycle::from($machine->billing_cycle)) ?? throw ValidationException::withMessages(['size_id' => "{$size->name} is not offered on this machine's billing ({$machine->billing_cycle})."]);
        $from = PriceReference::fromArray($machine->price_reference);
        $prices = $from === null ? [] : app(Prices::class)->quote($profile, ['from' => $from, 'to' => $to]);
        $compare = isset($prices['from'], $prices['to']) ? bccomp(Commitments::number($prices['to']['amount']['amount']), Commitments::number($prices['from']['amount']['amount']), 4) : 0;
        $direction = $compare > 0 ? 'up' : ($compare < 0 ? 'down' : 'same');
        $installments = $commitment['installments'] ?? [];
        $fullyInvoiced = (int) ($installments['invoiced'] ?? 0) >= (int) ($installments['count'] ?? PHP_INT_MAX);
        $nowAllowed = $direction !== 'down' || ($commitment['downgrade'] ?? null) !== 'term_end' || $fullyInvoiced;
        $before = ['instalment' => $installments['next']['amount'] ?? null, 'total' => $commitment['total'] ?? null];
        $after = null;
        if ($nowAllowed && $direction !== 'same' && is_string($part['subscription_item_id'] ?? null) && $profile->cloudbill_subscription_id !== null) {
            $preview = app(CloudBillClient::class)->post("subscriptions/{$profile->cloudbill_subscription_id}/changes/preview", ['timing' => 'immediate', 'proration_mode' => 'exact',
                'actions' => [['action' => 'update_item', 'item_id' => $part['subscription_item_id'], 'offering' => $to->offering]]])['data']['commitments'][0] ?? null;
            if (is_array($preview)) {
                $next = collect(is_array($preview['installments'] ?? null) ? $preview['installments'] : [])->firstWhere('status', 'scheduled');
                $after = ['instalment' => is_array($next) ? $next['amount'] : null, 'total' => $preview['total'] ?? null];
            }
        }

        return ['committed' => true, 'direction' => $direction, 'rule' => $commitment['downgrade'] ?? null, 'until' => $commitment['term']['end'] ?? null,
            'allowed_now' => $nowAllowed, 'before' => $before, 'after' => $after];
    }

    /**
     * Schedules a resize for the end of the machine's year paid monthly (the "only when the year ends" rule): made just
     * before it ends, when every instalment is invoiced — stopped, resized and started again if it was running.
     */
    public function scheduleResize(Machine $machine, string $sizeId, User $user): Machine
    {
        $size = Size::query()->offered()->find($sizeId);
        // shortcut: a custom plan isn't scheduled for the year's end (no stored vCPU/memory for it); resize now, or add them when asked.
        if ($size?->is_custom) {
            throw ValidationException::withMessages(['size_id' => 'A custom size can be chosen now, not for the end of the year.']);
        }
        if ($size === null || $size->disk_gb > 0 || $machine->boot_disk_gb === null) {
            throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        }
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        $until = $machine->paid_monthly ? $this->committedUntil($machine, $profile) : null;
        if ($until === null) {
            throw new ConflictHttpException('This machine is not paid monthly over a term: resize it now.');
        }
        // Stop, resize and start take a run of the scheduler each (every five minutes): begin half an hour before the end.
        $at = $until->subMinutes(30);
        $machine->forceFill(['scheduled_size_id' => $size->id, 'scheduled_resize_at' => $at->isPast() ? now() : $at, 'scheduled_restart' => false, 'scheduled_by' => $user->id])->save();
        $this->log($machine, 'resize', 'scheduled', "{$size->name} when the year ends ({$until->toFormattedDayDateString()})", $user);

        return $machine;
    }

    public function cancelScheduledResize(Machine $machine, User $user): Machine
    {
        if ($machine->scheduled_size_id !== null) {
            $machine->forceFill(['scheduled_size_id' => null, 'scheduled_resize_at' => null, 'scheduled_restart' => false, 'scheduled_by' => null])->save();
            $this->log($machine, 'resize', 'cancelled', 'The resize scheduled for the end of the term', $user);
        }

        return $machine;
    }

    /**
     * Moves each due scheduled resize one step: a running machine is stopped (and started again afterwards), a stopped
     * one resized, a resized one started. Busy machines wait; one that can't be resized is left as it was, the
     * schedule cleared and the requester told.
     */
    public function runScheduledResizes(): int
    {
        $steps = 0;
        foreach (Machine::query()->whereNotNull('scheduled_size_id')->where('scheduled_resize_at', '<=', now())->limit(100)->get() as $machine) {
            try {
                $machine = $this->refresh($machine);
                $by = $machine->scheduled_by === null ? null : User::query()->find($machine->scheduled_by);
                if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)) {
                    if (! $machine->status->isLive()) {
                        $machine->forceFill(['scheduled_size_id' => null, 'scheduled_resize_at' => null, 'scheduled_restart' => false])->save();
                    }

                    continue;   // busy: next time
                }
                if ($machine->size_id === $machine->scheduled_size_id) {
                    $restart = $machine->scheduled_restart && $machine->status === MachineStatus::Stopped;
                    $machine->forceFill(['scheduled_size_id' => null, 'scheduled_resize_at' => null, 'scheduled_restart' => false, 'scheduled_by' => null])->save();
                    if ($restart) {
                        $this->act($machine, 'start', $by);
                    }
                } elseif ($machine->status === MachineStatus::Running) {
                    $machine->forceFill(['scheduled_restart' => true])->save();
                    $this->act($machine, 'stop', $by);
                } else {
                    $this->resize($machine, (string) $machine->scheduled_size_id, $by);
                }
                $steps++;
            } catch (ValidationException|ConflictHttpException $exception) {
                $message = $exception instanceof ValidationException ? implode(' ', array_merge(...array_values($exception->errors()))) : $exception->getMessage();
                $restart = $machine->scheduled_restart && $machine->status === MachineStatus::Stopped;
                $machine->forceFill(['scheduled_size_id' => null, 'scheduled_resize_at' => null, 'scheduled_restart' => false, 'scheduled_by' => null])->save();
                $this->log($machine, 'resize', 'failed', "The resize scheduled for the end of the year: {$message}");
                if ($restart) {
                    $this->act($machine, 'start', null);
                }
            } catch (Throwable $exception) {
                report($exception);   // tried again next time
            }
        }

        return $steps;
    }

    /** When the machine's year paid monthly ends, while one is running (CloudBill's terms). */
    private function committedUntil(Machine $machine, BillingProfile $profile): ?CarbonImmutable
    {
        $term = collect(app(Terms::class)->of($profile))->firstWhere('key', "machine:{$machine->id}");
        $end = is_array($term) ? ($term['commitment']['term']['end'] ?? null) : null;

        return is_string($end) ? CarbonImmutable::parse($end) : null;
    }

    /**
     * A smaller size during a year paid monthly follows the rule it was committed under (CloudBill keeps or lowers the
     * instalments); only "when the year ends" refuses it now.
     */
    private function checkCommittedResize(Machine $machine, BillingProfile $profile, PriceReference $to): void
    {
        $term = collect(app(Terms::class)->of($profile))->firstWhere('key', "machine:{$machine->id}");
        $commitment = is_array($term) ? ($term['commitment'] ?? null) : null;
        if (! is_array($commitment) || ($commitment['downgrade'] ?? null) !== 'term_end'
            || (int) ($commitment['installments']['invoiced'] ?? 0) >= (int) ($commitment['installments']['count'] ?? PHP_INT_MAX)) {
            return;   // only "when the year ends" refuses, and not once every instalment is invoiced
        }
        $from = PriceReference::fromArray($machine->price_reference);
        $prices = $from === null ? [] : app(Prices::class)->quote($profile, ['from' => $from, 'to' => $to]);
        if (isset($prices['from'], $prices['to']) && bccomp(Commitments::number($prices['to']['amount']['amount']), Commitments::number($prices['from']['amount']['amount']), 4) < 0) {
            $until = CarbonImmutable::parse((string) $commitment['term']['end'])->toFormattedDayDateString();
            throw ValidationException::withMessages(['size_id' => "This machine is paid monthly over its term, until {$until}: a smaller size can be chosen when that term ends."]);
        }
    }

    private function log(Machine $machine, string $action, string $outcome, ?string $message, ?User $user = null): void
    {
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => $action, 'outcome' => $outcome,
            'message' => $message === null ? null : mb_substr($message, 0, 500), 'user_id' => $user?->id]);
        if ($outcome !== 'requested') {
            $this->tellRequester($machine, $action, $outcome, $message);
        }
    }

    /**
     * The person who asked hears how it went, when it is worth a notification: a new machine ready or failed, a resize
     * done, anything that failed. (Start, stop and reboot finishing are seen on the page.)
     */
    private function tellRequester(Machine $machine, string $action, string $outcome, ?string $message): void
    {
        $notice = match (true) {
            $action === 'create' && $outcome === 'succeeded' => ["{$machine->name} is ready", 'Your new machine is running'.($machine->public_ip === null ? '.' : " at {$machine->public_ip}."), 'success', 'machine.ready'],
            $action === 'resize' && $outcome === 'succeeded' => ["{$machine->name} was resized", "It is now {$machine->size->name}, stopped; start it when you're ready.", 'success', 'machine.resized'],
            $outcome === 'failed' => ["Couldn't {$action} {$machine->name}", $message ?? 'The cloud reported an error.', 'danger', 'machine.failed'],
            default => null,
        };
        if ($notice === null) {
            return;
        }
        $requester = (MachineEvent::query()->where('machine_id', $machine->id)->where('action', $action)->where('outcome', 'requested')
            ->whereNotNull('user_id')->latest()->value('user_id') ?? ($action === 'create' ? $machine->created_by : null));
        $user = $requester === null ? null : User::query()->whereKey($requester)->first();
        if ($user !== null) {
            app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, $notice[0], $notice[1], "/virtual-machines/{$machine->id}", $notice[2], $machine->organization_id, template: $notice[3], vars: ['machine' => $machine->name, 'ip' => $machine->public_ip, 'size' => $notice[3] === 'machine.resized' ? $machine->size->name : null, 'error' => $message]));
        }
    }
}
