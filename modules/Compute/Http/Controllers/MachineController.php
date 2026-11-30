<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Application\Machines;
use Modules\Compute\Domain\ComputeLimit;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Http\MachineJson;
use Modules\Compute\Http\Requests\MachineRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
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
        $list = Machine::query()->where('organization_id', $organization->id)->with(['region', 'image', 'size'])
            ->where(fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))
            ->latest()->get()->map(fn (Machine $m): Machine => $m->status->isBusy() ? $this->machines->refresh($m)->load(['region', 'image', 'size']) : $m);
        $prices = $this->priced($organization, $list->values()->all());
        $live = $list->filter(fn (Machine $m): bool => $m->status->isLive());

        return new JsonResponse(['data' => array_values($list->map(fn (Machine $m): array => MachineJson::of($m, $prices[$m->id] ?? null))->all()),
            'limits' => [...ComputeLimit::for($organization->id), 'machines' => $live->count(), 'vcpus' => $live->sum(fn (Machine $m): int => $m->size->cpu)]]);
    }

    /** Orders a machine (runs only while CloudBill says the account is ready: `billing.ready`). */
    public function store(MachineRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $machine = $this->machines->create($organization, $this->user($request), $request->machine())->load(['region', 'image', 'size']);

        return new JsonResponse(['data' => MachineJson::of($machine, $this->priced($organization, [$machine])[$machine->id] ?? null, events: true)], 201);
    }

    public function show(Request $request, Organization $organization, string $machine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->machines->refresh($this->find($organization, $machine))->load(['region', 'image', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, $this->priced($organization, [$found])[$found->id] ?? null, events: true)]);
    }

    /** start (needs a ready account), stop, reboot. */
    public function act(Request $request, Organization $organization, string $machine, string $action): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->machines->act($this->find($organization, $machine), $action, $this->user($request))->load(['region', 'image', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, events: true)]);
    }

    /** Destroys the machine and everything on it; the caller repeats the machine's name to confirm. */
    public function destroy(Request $request, Organization $organization, string $machine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($organization, $machine);
        if ($request->input('confirm_name') !== $found->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type the machine's name, {$found->name}, to confirm."]);
        }
        $found = $this->machines->act($found, 'destroy', $this->user($request))->load(['region', 'image', 'size']);

        return new JsonResponse(['data' => MachineJson::of($found, events: true)]);
    }

    /** CloudBill's total for about a month of this size (and its public IPv4), for the summary before ordering. */
    public function estimate(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['size_id' => ['required', 'uuid'], 'public_ipv4' => ['boolean']]);
        $size = Size::query()->offered()->find($request->string('size_id')->toString()) ?? throw new NotFoundHttpException;
        $references = array_values(array_filter([$size->priceReference(), $request->boolean('public_ipv4', true) ? Extra::offered(Extra::PUBLIC_IPV4)?->priceReference() : null]));
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();

        return new JsonResponse(['data' => ['object' => 'machine_estimate', 'monthly_total' => $profile === null ? null : $this->prices->monthlyTotal($profile, $references), 'hours' => (int) Prices::HOURS_PER_MONTH, 'excludes_tax' => true]]);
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
            }
        }
        try {
            return $profile === null ? [] : $this->prices->quote($profile, $references);
        } catch (Throwable $exception) {
            report($exception);   // the list still shows; prices come back on the next read

            return [];
        }
    }

    private function find(Organization $organization, string $id): Machine
    {
        return Machine::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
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
}
