<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Compute\Application\MachineAlerts;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAlertIncident;
use Modules\Compute\Domain\MachineAlertRule;
use Modules\Compute\Http\Requests\MachineAlertRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A machine's metric alerts (docs/MACHINE_ALERTS.md): its rules with their state, and recent incidents. */
final readonly class MachineAlertController
{
    public function __construct(private MachineAlerts $alerts) {}

    public function index(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $machine = $this->machine($request, $organization, $virtualMachine, Permission::ViewResources);
        $rules = MachineAlertRule::query()->where('machine_id', $machine->id)->orderBy('created_at')->get();
        $incidents = MachineAlertIncident::query()->with('rule')->where('machine_id', $machine->id)->latest('started_at')->limit(20)->get();

        return new JsonResponse(['data' => array_values($rules->map(static fn (MachineAlertRule $r): array => self::json($r))->all()),
            /** The last 20 times an alert fired, newest first. */
            'incidents' => array_values($incidents->map(static fn (MachineAlertIncident $i): array => ['id' => $i->id, 'rule_id' => $i->rule_id, 'alert' => $i->rule->describe(),
                'unit' => MachineAlertRule::METRICS[$i->rule->metric][1], 'peak' => $i->peak, 'started_at' => $i->started_at->toIso8601ZuluString(),
                'resolved_at' => $i->resolved_at?->toIso8601ZuluString(), 'resolution' => $i->resolution])->all()),
            'meta' => ['metrics' => array_map(static fn (array $m): array => ['label' => $m[0], 'unit' => $m[1]], MachineAlertRule::METRICS), 'durations' => MachineAlertRule::DURATIONS,
                'max' => MachineAlertRule::MAX_PER_MACHINE]]);
    }

    public function store(MachineAlertRequest $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $machine = $this->machine($request, $organization, $virtualMachine, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->alerts->save($machine, $request->rule(), $this->user($request)))], 201);
    }

    public function update(MachineAlertRequest $request, Organization $organization, string $virtualMachine, string $alert): JsonResponse
    {
        $machine = $this->machine($request, $organization, $virtualMachine, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->alerts->save($machine, $request->rule(), $this->user($request), $this->rule($machine, $alert)))]);
    }

    public function destroy(Request $request, Organization $organization, string $virtualMachine, string $alert): JsonResponse
    {
        $machine = $this->machine($request, $organization, $virtualMachine, Permission::ManageResources);
        $this->alerts->delete($this->rule($machine, $alert));

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private static function json(MachineAlertRule $r): array
    {
        return ['object' => 'machine_alert', 'id' => $r->id, 'metric' => $r->metric, 'threshold' => $r->thresholdText(), 'unit' => MachineAlertRule::METRICS[$r->metric][1],
            'duration_minutes' => $r->duration_minutes, 'is_enabled' => $r->is_enabled,
            /** ok, or firing (above the threshold for the whole window, until it comes back). */
            'state' => $r->state, 'description' => $r->describe(), 'created_at' => $r->created_at->toIso8601ZuluString()];
    }

    private function machine(Request $request, Organization $organization, string $id, Permission $permission): Machine
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
        $machine = Machine::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $machine->project_id);

        return $machine;
    }

    private function rule(Machine $machine, string $id): MachineAlertRule
    {
        return MachineAlertRule::query()->where('machine_id', $machine->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new \LogicException('Route requires a signed-in user.');
    }
}
