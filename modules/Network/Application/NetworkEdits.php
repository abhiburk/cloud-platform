<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Editing (name, description) and restarting a network or a VPC (CloudStack's updateNetwork / restartNetwork,
 * updateVPC / restartVPC). A restart with cleanup makes the router again: a short outage. Shared networks are the
 * provider's (edited by staff); L2 networks have no router to restart. A network's range can't change once made.
 * Jobs, finished when read (Networks::refresh, Vpcs::refresh).
 */
final readonly class NetworkEdits
{
    public function __construct(private Connections $connections) {}

    /**
     * @template T of Network|Vpc
     *
     * @param  T  $owner
     * @return T
     */
    public function update(Network|Vpc $owner, string $name, ?string $description): Network|Vpc
    {
        $this->ready($owner);
        if ($owner instanceof Network && $owner->kind === 'shared') {
            throw new ConflictHttpException('A shared network is the provider\'s: it can\'t be changed here.');
        }
        $taken = ($owner instanceof Vpc ? Vpc::query()->whereNotIn('status', ['deleted', 'failed']) : Network::query()->where('status', '!=', 'deleted'))
            ->where('project_id', $owner->project_id)->where('name', $name)->whereKeyNot($owner->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'This project already has one with this name.']);
        }
        if ($name === $owner->name && $description === $owner->description) {
            return $owner;
        }
        try {
            $job = $owner instanceof Vpc
                ? $this->connections->forRegion($owner->region_id, 'vpc')->updateVpc($owner->provider_vpc_id, $name, $description)
                : $this->connections->forRegion($owner->region_id, 'isolated_networks')->updateNetwork($owner->provider_network_id, $name, $description);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['name' => $error->getMessage()]);
        }
        // The names are the portal's own too: shown at once; a failure is told by the job.
        $owner->forceFill(['name' => $name, 'description' => $description, 'pending_operation' => 'update', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $owner;
    }

    /**
     * @template T of Network|Vpc
     *
     * @param  T  $owner
     * @return T
     */
    public function restart(Network|Vpc $owner, bool $cleanup): Network|Vpc
    {
        $this->ready($owner);
        if ($owner instanceof Network && $owner->kind !== 'isolated') {
            throw new ConflictHttpException($owner->kind === 'shared' ? 'A shared network is the provider\'s: it can\'t be restarted here.' : 'This network has no router to restart.');
        }
        try {
            $job = $owner instanceof Vpc
                ? $this->connections->forRegion($owner->region_id, 'vpc')->restartVpc($owner->provider_vpc_id, $cleanup)
                : $this->connections->forRegion($owner->region_id, 'isolated_networks')->restartNetwork($owner->provider_network_id, $cleanup);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $owner->forceFill(['pending_operation' => 'restart', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $owner;
    }

    private function ready(Network|Vpc $owner): void
    {
        $ok = $owner instanceof Vpc ? $owner->status === VpcStatus::Ready : in_array($owner->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true);
        if (! $ok || $owner->pending_operation !== null) {
            throw new ConflictHttpException('It is busy. Try again when it has finished.');
        }
    }
}
