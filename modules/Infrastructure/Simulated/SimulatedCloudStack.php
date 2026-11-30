<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Simulated;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ComputeOffering;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\Template;
use Modules\Infrastructure\Contracts\VirtualMachine;
use Modules\Infrastructure\Contracts\Zone;
use stdClass;

/**
 * A stand-in CloudStack (design pack §5). Its own tables hold zones, templates, offerings, machines and async jobs.
 * Every change is a job that finishes `jobSeconds` after it starts; a job is settled when it is next read (job() or
 * virtualMachine()), so no worker is needed and tests move time with the clock. `failNext()` makes the next job of an
 * operation fail, to exercise error screens.
 */
final readonly class SimulatedCloudStack implements CloudProvider
{
    private const string FAIL_KEY = 'simulated-cloudstack.fail-next.';

    public function __construct(private ConnectionInterface $db, private Cache $cache, private int $jobSeconds) {}

    /** Make the next job of this operation (deploy, start, stop, reboot, destroy) fail with this message. */
    public function failNext(string $operation, string $message = 'Insufficient capacity in this zone.'): void
    {
        $this->cache->put(self::FAIL_KEY.$operation, $message, 3600);
    }

    public function zones(): array
    {
        return array_values($this->db->table('sim_zones')->orderBy('name')->get()->map(static fn (stdClass $z): Zone => new Zone($z->id, $z->code, $z->name))->all());
    }

    public function templates(string $zoneId): array
    {
        return array_values($this->db->table('sim_templates')->where('zone_id', $zoneId)->orderBy('name')->get()
            ->map(static fn (stdClass $t): Template => new Template($t->id, $t->name, $t->os_family, (int) $t->min_disk_gb))->all());
    }

    public function computeOfferings(): array
    {
        return array_values($this->db->table('sim_compute_offerings')->orderBy('cpu')->orderBy('memory_mb')->get()
            ->map(static fn (stdClass $o): ComputeOffering => new ComputeOffering($o->id, $o->code, $o->name, (int) $o->cpu, (int) $o->memory_mb, (int) $o->disk_gb))->all());
    }

    public function deployVirtualMachine(DeployVirtualMachine $request): AsyncJob
    {
        return $this->db->transaction(function () use ($request): AsyncJob {
            $template = $this->db->table('sim_templates')->where('id', $request->templateId)->where('zone_id', $request->zoneId)->first();
            if ($template === null || ! $this->db->table('sim_compute_offerings')->where('id', $request->computeOfferingId)->exists()) {
                throw new ProviderError('Unknown zone, template or compute offering.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_virtual_machines')->insert([
                'id' => $id, 'name' => $request->name, 'state' => 'Starting', 'zone_id' => $request->zoneId, 'template_id' => $request->templateId,
                'compute_offering_id' => $request->computeOfferingId, 'ssh_public_key' => $request->sshPublicKey,
                'public_ip' => $request->publicIp ? $this->freePublicIp($request->zoneId) : null, 'private_ip' => $this->nextPrivateIp(),
                'created_at' => $this->now(), 'updated_at' => $this->now(),
            ]);

            return $this->startJob('deploy', $id);
        });
    }

    public function startVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'start', ['Stopped'], 'Starting');
    }

    public function stopVirtualMachine(string $virtualMachineId, bool $forced = false): AsyncJob
    {
        return $this->transition($virtualMachineId, 'stop', $forced ? ['Running', 'Starting', 'Error'] : ['Running'], 'Stopping');
    }

    public function rebootVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'reboot', ['Running'], null);
    }

    public function destroyVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'destroy', ['Running', 'Stopped', 'Error'], null);
    }

    public function virtualMachine(string $virtualMachineId): ?VirtualMachine
    {
        $this->settle($this->pendingJobIds($virtualMachineId));
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();

        return $vm === null ? null : new VirtualMachine($vm->id, $vm->name, $vm->state, $vm->zone_id, $vm->template_id, $vm->compute_offering_id, $vm->public_ip, $vm->private_ip);
    }

    public function job(string $jobId): AsyncJob
    {
        $this->settle([$jobId]);
        $job = $this->db->table('sim_async_jobs')->where('id', $jobId)->first() ?? throw new ProviderError("Unknown job {$jobId}.");

        return new AsyncJob($job->id, $job->operation, $job->status, $job->virtual_machine_id, $job->error);
    }

    /** @param  list<string>  $allowedFrom */
    private function transition(string $virtualMachineId, string $operation, array $allowedFrom, ?string $during): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $operation, $allowedFrom, $during): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if (! in_array($vm->state, $allowedFrom, true)) {
                throw new ProviderError("Cannot {$operation} a machine that is {$vm->state}.");
            }
            if ($during !== null) {
                $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['state' => $during, 'updated_at' => $this->now()]);
            }

            return $this->startJob($operation, $virtualMachineId);
        });
    }

    private function startJob(string $operation, string $virtualMachineId): AsyncJob
    {
        $failure = $this->cache->pull(self::FAIL_KEY.$operation);
        $id = (string) Str::uuid7();
        $this->db->table('sim_async_jobs')->insert([
            'id' => $id, 'operation' => $operation, 'status' => 'pending', 'virtual_machine_id' => $virtualMachineId,
            'will_fail' => is_string($failure), 'error' => is_string($failure) ? mb_substr($failure, 0, 500) : null,
            'completes_at' => $this->now()->addSeconds($this->jobSeconds), 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);

        return new AsyncJob($id, $operation, 'pending', $virtualMachineId);
    }

    /**
     * Finishes the given jobs whose time has come, applying their effect on the machine.
     *
     * @param  list<string>  $jobIds
     */
    private function settle(array $jobIds): void
    {
        if ($jobIds === []) {
            return;
        }
        $this->db->transaction(function () use ($jobIds): void {
            $due = $this->db->table('sim_async_jobs')->whereIn('id', $jobIds)->where('status', 'pending')->where('completes_at', '<=', $this->now())->orderBy('created_at')->lockForUpdate()->get();
            foreach ($due as $job) {
                $failed = (bool) $job->will_fail;
                [$success, $failure] = match ($job->operation) {
                    'deploy' => ['Running', 'Error'],
                    'start' => ['Running', 'Stopped'],
                    'stop' => ['Stopped', 'Running'],
                    'reboot' => ['Running', 'Running'],
                    default => ['Destroyed', null],
                };
                $state = $failed ? $failure : $success;
                if ($state !== null) {
                    $this->db->table('sim_virtual_machines')->where('id', $job->virtual_machine_id)
                        ->update(['state' => $state, 'updated_at' => $this->now(), ...($state === 'Destroyed' ? ['public_ip' => null] : [])]);
                }
                $this->db->table('sim_async_jobs')->where('id', $job->id)->update(['status' => $failed ? 'failed' : 'succeeded', 'updated_at' => $this->now()]);
            }
        });
    }

    /** @return list<string> */
    private function pendingJobIds(string $virtualMachineId): array
    {
        return array_values(array_map(strval(...), $this->db->table('sim_async_jobs')->where('virtual_machine_id', $virtualMachineId)->where('status', 'pending')->pluck('id')->all()));
    }

    private function freePublicIp(string $zoneId): string
    {
        $prefix = (string) $this->db->table('sim_zones')->where('id', $zoneId)->value('public_ip_prefix');
        $used = $this->db->table('sim_virtual_machines')->whereNotNull('public_ip')->where('public_ip', 'like', $prefix.'%')->pluck('public_ip')->all();
        for ($octet = 10; $octet <= 254; $octet++) {
            if (! in_array($prefix.$octet, $used, true)) {
                return $prefix.$octet;
            }
        }
        throw new ProviderError('No public IPv4 addresses left in this zone.');
    }

    private function nextPrivateIp(): string
    {
        $n = $this->db->table('sim_virtual_machines')->count() + 10;

        return '10.20.'.intdiv($n, 250).'.'.($n % 250 + 2);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }
}
