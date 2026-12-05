<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Coupons;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Application\AffinityGroups;
use Modules\Compute\Application\MachineAddons;
use Modules\Compute\Application\MachineConsole;
use Modules\Compute\Application\MachineIsos;
use Modules\Compute\Application\MachineMetrics;
use Modules\Compute\Application\MachineNics;
use Modules\Compute\Application\MachineReinstall;
use Modules\Compute\Application\MachineRename;
use Modules\Compute\Application\Machines;
use Modules\Compute\Application\MachineSettings;
use Modules\Compute\Application\MachineSshKeys;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Http\MachineJson;
use Modules\Compute\Http\Requests\MachineMetricsRequest;
use Modules\Compute\Http\Requests\MachineRequest;
use Modules\Network\Application\SecurityGroups;
use Modules\Network\Domain\Network;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Machines: any member sees them; creating and acting needs `resources.manage` (owner, admin, member). */
final readonly class MachineController
{
    public function __construct(private Machines $machines, private Prices $prices) {}

    /** The organization's machines (destroyed ones for 7 days), with CloudBill's hourly price and the limits in use. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $gone = ['destroyed', 'failed'];
        $request->validate(['project_id' => ['nullable', 'uuid']]);
        $page = FilteredPage::of($request, Machine::query()->where('organization_id', $organization->id)->when(Membership::of($request, $organization)->projectIds() !== null, fn ($q) => $q->whereIn('project_id', Membership::of($request, $organization)->projectIds() ?? []))->with(['region', 'image.operatingSystem', 'size', 'project'])
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            ->where(fn ($q) => $q->whereNotIn('status', $gone)->orWhere('updated_at', '>', now()->subDays(7)))->latest()->orderByDesc('id'), [
                'live' => fn ($q) => $q->whereNotIn('status', $gone),
                'running' => fn ($q) => $q->whereNotIn('status', [...$gone, 'stopped']),
                'stopped' => fn ($q) => $q->where('status', 'stopped'),
                'gone' => fn ($q) => $q->whereIn('status', $gone),
            ]);
        // Only the rows on this page are brought up to date with the cloud.
        $list = $page->items->map(fn (Machine $m): Machine => $m->status->isBusy() ? $this->machines->refresh($m)->load(['region', 'image.operatingSystem', 'size']) : $m);
        $prices = $this->priced($organization, $list->values()->all());
        $live = Machine::query()->where('organization_id', $organization->id)->whereNotIn('status', $gone)->with('size')->get();

        return new JsonResponse(['data' => array_values($list->map(fn (Machine $m): array => MachineJson::of($m, $prices[$m->id] ?? null))->all()), 'meta' => $page->meta,
            'limits' => [...self::limits($organization->id), 'machines' => $live->count(), 'vcpus' => $live->sum(fn (Machine $m): int => $m->cpu)]]);
    }

    /** Orders a machine (runs only while CloudBill says the account is ready: `billing.ready`). */
    public function store(MachineRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        [[$machine, $password], $coupon] = app(Coupons::class)->atCheckout(BillingProfile::for($organization), $request->input('coupon'),
            fn (): array => $this->machines->create($organization, $this->user($request), [...$request->machine(), 'project_id' => $this->project($request, $organization)]));
        $machine->load(['region', 'image.operatingSystem', 'size']);

        // The password, for templates that set one (Windows by default): in this answer only, never stored or shown again.
        return new JsonResponse(['data' => [...MachineJson::of($machine, $this->priced($organization, [$machine])[$machine->id] ?? null, events: true), 'initial_password' => $password, 'coupon' => $coupon]], 201);
    }

    public function show(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->machines->followState($this->machines->refresh($this->find($organization, $virtualMachine)))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    /** CPU, memory, disk and network: the latest reading (null unless it is recent) and a chart series for `range`. */
    public function metrics(MachineMetricsRequest $request, Organization $organization, string $virtualMachine, MachineMetrics $metrics): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => $metrics->series($this->find($organization, $virtualMachine)->load('size'), $request->range())]);
    }

    /** start (needs a ready account), stop, reboot. */
    public function act(Request $request, Organization $organization, string $virtualMachine, string $action): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->machines->act($this->find($organization, $virtualMachine), $action, $this->user($request))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, events: true)]);
    }

    /** Adds an add-on (docs/ADDONS.md): billed from when it works; staff may set it up first. */
    public function addAddon(Request $request, Organization $organization, string $virtualMachine, MachineAddons $addons): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['code' => ['required', 'string', 'max:60']]);
        $addon = $addons->add($this->find($organization, $virtualMachine), $request->string('code')->toString(), $this->user($request));

        return new JsonResponse(['data' => MachineAddons::json($addon->load('extra'))], 201);
    }

    /** Removes an add-on: its billing ends now. */
    public function removeAddon(Request $request, Organization $organization, string $virtualMachine, string $addon, MachineAddons $addons): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = MachineAddon::query()->with('extra')->where('machine_id', $this->find($organization, $virtualMachine)->id)->findOrFail($addon);

        return new JsonResponse(['data' => MachineAddons::json($addons->remove($found))]);
    }

    /** A new Administrator password for a stopped Windows machine: in this answer only, never stored or shown again. */
    public function resetPassword(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $password = $this->machines->resetPassword($this->find($organization, $virtualMachine), $this->user($request));

        return new JsonResponse(['data' => ['password' => $password]]);
    }

    /** The machine's settings staff let customers change, with their values and suggested values. */
    public function settings(Request $request, Organization $organization, string $virtualMachine, MachineSettings $settings): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => $settings->of($this->find($organization, $virtualMachine))]);
    }

    /** Changes settings of the stopped machine (null clears one); only those staff allow. */
    public function updateSettings(Request $request, Organization $organization, string $virtualMachine, MachineSettings $settings): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['settings' => ['required', 'array', 'min:1', 'max:30'], 'settings.*' => ['nullable', 'string', 'max:255']]);
        $machine = $this->find($organization, $virtualMachine);
        /** @var array<string, string|null> $changes */
        $changes = array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, (array) $request->input('settings'));
        $settings->update($machine, $changes, $this->user($request));

        return new JsonResponse(['data' => $settings->of($machine)]);
    }

    /** Sets the stopped machine's security groups, on a network with them (all at once; none: the cloud's default group). */
    public function setSecurityGroups(Request $request, Organization $organization, string $virtualMachine, SecurityGroups $groups): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['security_group_ids' => ['present', 'array', 'max:10'], 'security_group_ids.*' => ['uuid']]);
        $groups->setForMachine($this->find($organization, $virtualMachine), array_values(array_map('strval', (array) $request->input('security_group_ids', []))), $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    /** Sets the stopped machine's affinity groups (all of them; an empty list takes it out of every group). */
    public function setAffinityGroups(Request $request, Organization $organization, string $virtualMachine, AffinityGroups $groups): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['affinity_group_ids' => ['present', 'array', 'max:10'], 'affinity_group_ids.*' => ['uuid']]);
        $groups->setForMachine($this->find($organization, $virtualMachine), array_values(array_map('strval', (array) $request->input('affinity_group_ids', []))), $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    /** The machine's network interfaces, with the portal's network of each. */
    public function nics(Request $request, Organization $organization, string $virtualMachine, MachineNics $nics): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => array_map(static fn (array $n): array => ['object' => 'machine_nic', 'id' => $n['nic']->id, 'ip_address' => $n['nic']->ipAddress,
            'mac_address' => $n['nic']->macAddress, 'is_default' => $n['nic']->isDefault,
            'network' => $n['network'] === null ? null : ['id' => $n['network']->id, 'name' => $n['network']->name, 'kind' => $n['network']->kind, 'cidr' => $n['network']->cidr]],
            $nics->of($this->find($organization, $virtualMachine)))]);
    }

    /** Adds one of the organization's networks to the machine (an address in it, or the one given). */
    public function addNic(Request $request, Organization $organization, string $virtualMachine, MachineNics $nics): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['network_id' => ['required', 'uuid'], /** A free address of the network; one is picked when left out. */ 'ip_address' => ['nullable', 'ipv4']]);
        $nics->add($this->find($organization, $virtualMachine), $request->string('network_id')->toString(), $request->filled('ip_address') ? $request->string('ip_address')->toString() : null, $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    public function removeNic(Request $request, Organization $organization, string $virtualMachine, string $nic, MachineNics $nics): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $nics->remove($this->find($organization, $virtualMachine), $nic, $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    public function defaultNic(Request $request, Organization $organization, string $virtualMachine, string $nic, MachineNics $nics): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $nics->makeDefault($this->find($organization, $virtualMachine), $nic, $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    /** Reinstalls the machine from another image: its boot disk starts over; a licence change is billed from then. */
    public function reinstall(Request $request, Organization $organization, string $virtualMachine, MachineReinstall $reinstall): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['image_id' => ['required', 'uuid']]);
        $reinstall->reinstall($this->find($organization, $virtualMachine), $request->string('image_id')->toString(), $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    /** Puts another SSH key on the stopped machine (images taking their key from the cloud); applies on its next start. */
    public function resetSshKey(Request $request, Organization $organization, string $virtualMachine, MachineSshKeys $keys): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['ssh_key_id' => ['required', 'uuid']]);
        $keys->reset($this->find($organization, $virtualMachine), $request->string('ssh_key_id')->toString(), $this->user($request));

        return $this->show($request, $organization, $virtualMachine);
    }

    /** Renames the machine: its hostname (while stopped) and/or its display name (null clears it). */
    public function update(Request $request, Organization $organization, string $virtualMachine, MachineRename $rename): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** The hostname: lower-case letters, digits and hyphens. Changes only while the machine is stopped. */
            'name' => ['sometimes', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            /** Free text shown instead of the hostname; null clears it. */
            'display_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ], ['name.regex' => 'Use lower-case letters, digits and hyphens, not starting or ending with a hyphen.']);
        $machine = $rename->rename($this->find($organization, $virtualMachine), $request->has('name') ? $request->string('name')->toString() : null,
            $request->filled('display_name') ? trim($request->string('display_name')->toString()) : null, $request->has('display_name'), $this->user($request));

        return $this->show($request, $organization, $machine->id);
    }

    /** A short-lived URL of the running machine's console (open it, or copy it: it soon stops working). */
    public function console(Request $request, Organization $organization, string $virtualMachine, MachineConsole $console): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $url = $console->url($this->find($organization, $virtualMachine), $this->user($request), $request->ip());

        return new JsonResponse(['data' => ['object' => 'machine_console', 'url' => $url]]);
    }

    /** Destroys the machine and everything on it; the caller repeats the machine's name to confirm. */
    public function destroy(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($organization, $virtualMachine);
        if ($request->input('confirm_name') !== $found->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type the machine's name, {$found->name}, to confirm."]);
        }
        $found = $this->machines->act($found, 'destroy', $this->user($request))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, events: true)]);
    }

    /**
     * CloudBill's total for one period of a choice (hourly: about a month, 730 h; monthly / yearly: one period, charged
     * upfront) and, for a prepaid fixed term, whether the wallet covers it.
     */
    public function estimate(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['size_id' => ['required', 'uuid'], 'cpu' => ['nullable', 'integer', 'between:1,512'], 'memory_gb' => ['nullable', 'integer', 'between:1,4096'], 'project_id' => ['nullable', 'uuid'], 'image_id' => ['nullable', 'uuid'], 'public_ipv4' => ['boolean'], 'billing_cycle' => ['sometimes', BillingCycle::rule()], 'paid_monthly' => ['sometimes', 'boolean'],
            'network_id' => ['nullable', 'uuid'], 'shared_network_type_id' => ['nullable', 'uuid'], 'region_id' => ['nullable', 'uuid'], 'boot_disk_gb' => ['nullable', 'integer', 'between:1,2000'],
            'volumes' => ['sometimes', 'array', 'max:4'], 'volumes.*' => ['integer', 'between:10,2000'], 'coupon' => ['nullable', 'string', 'max:50'],
            'addons' => ['sometimes', 'array', 'max:10'], 'addons.*' => ['string', 'max:60']]);
        $size = Size::query()->offered()->find($request->string('size_id')->toString()) ?? throw new NotFoundHttpException;
        $image = $request->filled('image_id') ? Image::query()->with('licence')->find($request->string('image_id')->toString()) : null;
        $cycle = BillingCycle::from($request->string('billing_cycle', 'hourly')->toString());
        $network = $request->filled('network_id') ? Network::query()->where('organization_id', $organization->id)->find($request->string('network_id')->toString()) : null;
        $region = $request->filled('region_id') ? Region::query()->find($request->string('region_id')->toString()) : null;
        $estimate = $this->machines->estimate($organization, $size, $image, $request->boolean('public_ipv4', true), $cycle, $network, $region,
            $request->filled('boot_disk_gb') ? $request->integer('boot_disk_gb') : null, array_values(array_map('intval', (array) $request->input('volumes', []))), $this->project($request, $organization),
            $request->boolean('paid_monthly'), $request->filled('coupon') ? trim($request->string('coupon')->toString()) : null, array_values(array_map('strval', (array) $request->input('addons', []))),
            $request->filled('shared_network_type_id'), $request->filled('cpu') ? $request->integer('cpu') : null, $request->filled('memory_gb') ? $request->integer('memory_gb') : null);

        return new JsonResponse(['data' => ['object' => 'machine_estimate', 'coupon' => $estimate['coupon'] ?? null, 'total_after_coupon' => $estimate['total_after_coupon'] ?? null, 'billing_cycle' => $cycle->value, 'period' => $cycle->isHourly() ? 'month' : $cycle->unit(),
            'hours' => $cycle->isHourly() ? (int) Prices::HOURS_PER_MONTH : null, 'total' => $estimate['total'], 'wallet_covers' => $estimate['wallet_covers'], 'excludes_tax' => true,
            // Yearly, paid monthly: the first instalment (charged now), the year's total and the number of instalments.
            'instalments' => $estimate['instalments'] ?? null, 'paid_monthly' => app(Commitments::class)->rulesByCycle($size->offeringCode())]]);
    }

    /** Moves the machine to hourly, monthly or yearly billing (prorated in CloudBill; unused prepaid time credited). */
    /**
     * Moves a stopped machine to another size (CPU and memory; its disks stay), or (`timing` term_end) schedules it for
     * the end of its year paid monthly: then stopped, resized and started again.
     */
    public function resize(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['size_id' => ['required', 'uuid'], 'timing' => ['sometimes', 'in:now,term_end'], 'cpu' => ['nullable', 'integer', 'between:1,512'], 'memory_gb' => ['nullable', 'integer', 'between:1,4096']]);
        $machine = $this->find($organization, $virtualMachine);
        $size = $request->string('size_id')->toString();
        $found = ($request->input('timing') === 'term_end' ? $this->machines->scheduleResize($machine, $size, $this->user($request))
            : $this->machines->resize($machine, $size, $this->user($request), $request->filled('cpu') ? $request->integer('cpu') : null, $request->filled('memory_gb') ? $request->integer('memory_gb') : null))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    /** What resizing to a size would do to its year paid monthly (CloudBill's preview): the instalment before and after, and whether it can happen now. */
    public function resizePreview(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['size_id' => ['required', 'uuid']]);

        return new JsonResponse(['data' => ['object' => 'resize_preview', ...$this->machines->resizePreview($this->find($organization, $virtualMachine), $request->string('size_id')->toString())]]);
    }

    /** Cancels a resize scheduled for the end of the year. */
    public function cancelScheduledResize(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->machines->cancelScheduledResize($this->find($organization, $virtualMachine), $this->user($request))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    public function billing(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['billing_cycle' => ['required', BillingCycle::rule()], 'paid_monthly' => ['sometimes', 'boolean'], 'timing' => ['sometimes', 'in:now,term_end']]);
        $machine = $this->find($organization, $virtualMachine);
        $to = $request->string('billing_cycle')->toString();
        // Now (prorated: unused time credited), or at the end of the current term (that term used in full, the next not charged).
        $found = ($request->input('timing') === 'term_end'
            ? $this->machines->scheduleBillingSwitch($machine, $to, $this->user($request))
            : $this->machines->changeBillingCycle($this->machines->cancelBillingSwitch($machine, $this->user($request)), $to, $this->user($request), $request->boolean('paid_monthly')))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    /** Cancels a change of billing scheduled for the end of the term. */
    public function cancelBillingSwitch(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->machines->cancelBillingSwitch($this->find($organization, $virtualMachine), $this->user($request))->load(['region', 'image.operatingSystem', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    /**
     * @param  array<int, Machine>  $machines
     * @return array<string, array<string, mixed>>
     */
    private function priced(Organization $organization, array $machines): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $references = [];
        foreach ($machines as $m) {
            if ($m->status->isLive() && ($reference = Machine::reference($m->price_reference)) !== null) {
                $references[$m->id] = $reference;
                if (($memory = Machine::reference($m->memory_price_reference)) !== null) {
                    $references["{$m->id}:memory"] = $memory;   // a custom plan's memory, billed apart: shown as one price
                }
            }
        }
        try {
            $quoted = $profile === null ? [] : $this->prices->quote($profile, $references);
            foreach ($quoted as $key => $memory) {
                if (! str_ends_with((string) $key, ':memory') || ! isset($quoted[$id = substr((string) $key, 0, -7)])) {
                    continue;
                }
                $quoted[$id]['amount']['amount'] = self::plus($quoted[$id]['amount']['amount'], $memory['amount']['amount']);
                if (isset($quoted[$id]['monthly'], $memory['monthly'])) {
                    $quoted[$id]['monthly']['amount'] = self::plus($quoted[$id]['monthly']['amount'], $memory['monthly']['amount']);
                }
                unset($quoted[$key]);
            }

            return $quoted;
        } catch (Throwable $exception) {
            report($exception);   // the list still shows; prices come back on the next read

            return [];
        }
    }

    /** @return numeric-string the sum, to the finer of the two amounts' decimals (2.20 + 2.00 = 4.20; 0.011 + 0.25 = 0.261) */
    private static function plus(string $a, string $b): string
    {
        $decimals = static fn (string $n): int => str_contains($n, '.') ? strlen(substr($n, strpos($n, '.') + 1)) : 0;

        return bcadd(is_numeric($a) ? $a : '0', is_numeric($b) ? $b : '0', max($decimals($a), $decimals($b)));
    }

    /** The ISOs offered in the machine's region, and the one in its CD drive. */
    public function isos(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $machine = app(MachineIsos::class)->settle($this->find($organization, $virtualMachine));

        return new JsonResponse(['data' => ['offered' => app(MachineIsos::class)->offered($machine->region_id, $machine), 'attached' => self::iso($machine)]]);
    }

    /** Put one of the region's ISOs in the machine's CD drive (boot from it after a restart, or mount it). */
    public function attachIso(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['iso_id' => ['required', 'string', 'max:100']]);
        $machine = app(MachineIsos::class)->attach($this->find($organization, $virtualMachine), $request->string('iso_id')->toString());

        return new JsonResponse(['data' => self::iso($machine)]);
    }

    public function detachIso(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::iso(app(MachineIsos::class)->detach($this->find($organization, $virtualMachine)))]);
    }

    /** @return array{id: string, name: string|null, status: string, failure_message: string|null}|null */
    private static function iso(Machine $m): ?array
    {
        return $m->iso_status === null ? ($m->iso_failure === null ? null : ['id' => '', 'name' => null, 'status' => 'failed', 'failure_message' => $m->iso_failure])
            : ['id' => (string) $m->iso_id, 'name' => $m->iso_name, 'status' => $m->iso_status, 'failure_message' => $m->iso_failure];
    }

    private function find(Organization $organization, string $id): Machine
    {
        $found = Machine::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);   // a member limited to some projects sees only theirs

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new \LogicException('Route requires a signed-in user.');
    }

    /** The project a request works in: the one given (`project_id`, the organization's), else the member's current, else the default. */
    private function project(Request $request, Organization $organization): string
    {
        return app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
    }

    /** @return array{max_machines: int|null, max_vcpus: int|null, max_volume_gb: int|null, max_networks: int|null} the organization's limits in total (Quotas) */
    private static function limits(string $organizationId): array
    {
        $quotas = app(Quotas::class);

        return ['max_machines' => $quotas->limit($organizationId, 'compute.machines'), 'max_vcpus' => $quotas->limit($organizationId, 'compute.vcpus'),
            'max_volume_gb' => $quotas->limit($organizationId, 'storage.disk_gb'), 'max_networks' => $quotas->limit($organizationId, 'network.networks')];
    }
}
