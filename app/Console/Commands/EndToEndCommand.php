<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Str;
use Modules\Billing\Application\BillingSetup;
use Modules\Billing\Application\Funding;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Application\Verification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Application\Machines;
use Modules\Compute\Application\SshKeys;
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Domain\Connection;
use Modules\Kubernetes\Application\Clusters;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\ObjectStorage\Application\Buckets;
use Modules\ObjectStorage\Domain\Bucket;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Volume;
use RuntimeException;
use Throwable;

/**
 * One customer's whole journey against the real CloudBill this portal is configured for (docs/DEPLOYMENT.md, B3), on
 * the simulated cloud: sign-up, billing set up (postpaid), identity verified, a card saved, CloudBill says ready; a
 * machine, a volume and a Kubernetes cluster made, each registered in CloudBill; then deleted and ended there.
 * Checks that the two apps still agree, which their own test suites (each faking the other) can't. Development only:
 * it creates a real CloudBill customer ("E2E …", kept: billing records are never deleted).
 */
final class EndToEndCommand extends Command
{
    protected $signature = 'platform:e2e {--keep : Leave the machine, volume and cluster running}';

    protected $description = 'Development: a customer\'s whole journey against the real CloudBill, on the simulated cloud';

    private int $failures = 0;

    private ?User $user = null;

    private ?Organization $organization = null;

    private ?BillingProfile $profile = null;

    private ?Machine $machine = null;

    private ?Volume $volume = null;

    private ?KubernetesCluster $cluster = null;

    private ?Bucket $bucket = null;

    public function handle(CloudBillClient $cloudBill): int
    {
        if (! app()->isLocal()) {
            $this->error('Development only: it creates a CloudBill customer and simulates a saved card.');

            return self::FAILURE;
        }
        $region = Region::query()->offered()->whereIn('connection_id', Connection::query()->where('simulated', true)->select('id'))->first();
        if ($region === null || ! $cloudBill->isConfigured()) {
            $this->error('Needs an offered simulated region (php artisan platform:simulator:install) and CloudBill configured.');

            return self::FAILURE;
        }
        $stamp = now()->format('Ymd-His');

        $this->step('Sign-up: a person and their organization', function () use ($stamp): string {
            $this->user = User::query()->forceCreate(['name' => "E2E {$stamp}", 'email' => "e2e-{$stamp}-".Str::lower(Str::random(4)).'@example.invalid',
                'password' => Str::password(32), 'email_verified_at' => now()]);
            $this->organization = app(OrganizationService::class)->create($this->user(), "E2E {$stamp}");

            return $this->organization()->name;
        });
        $this->step('Billing set up in CloudBill (individual, India, postpaid INR)', function (): string {
            $this->profile = app(BillingSetup::class)->setUp($this->organization(), ['customer' => ['type' => 'individual', 'legal_name' => "E2E {$this->organization()->name}",
                'email' => $this->user()->email, 'country_code' => 'IN'], 'address' => ['line1' => '1 Test Road', 'city' => 'Pune', 'subdivision_code' => 'IN-MH', 'postal_code' => '411001'],
                'billing_account' => ['currency' => 'INR', 'payment_model' => 'postpaid']]);

            return 'customer '.$this->profile()->cloudbill_customer_id;
        });
        $this->step('Identity verified (simulated PAN), reported to CloudBill', function (): string {
            $check = app(Verification::class)->verify($this->profile(), $this->user(), 'pan', ['pan' => 'E2E'.strtoupper(Str::random(6)).'A'], (string) $this->user()->name);

            return $check->status === 'verified' ? 'verified' : throw new RuntimeException("The check is {$check->status}.");
        });
        $this->step('A card saved; CloudBill says the account is ready', function (): string {
            app(Funding::class)->simulateSavedCard($this->profile());
            $profile = app(Readiness::class)->refresh($this->profile()->refresh());

            return $profile->ready_for_service ? 'ready for service' : throw new RuntimeException('Not ready: '.($profile->readiness_reason ?? 'no reason given').'.');
        });

        $project = fn (): string => app(Projects::class)->defaultFor($this->organization())->id;
        $plan = Size::query()->offered()->where('is_custom', false)->where('cpu', '>=', 2)->where('memory_mb', '>=', 2048)->orderBy('cpu')->get()
            ->first(fn (Size $size): bool => ($o = $size->offeringIn($region->id)) !== null && ! $o->isCustom());
        $image = Image::query()->public()->where('is_enabled', true)->get()->first(fn (Image $i): bool => $i->offeringIn($region->id) !== null);

        $this->step("A machine in {$region->name} runs and is billed", function () use ($region, $plan, $image, $project): string {
            // Sign-in is by key: a fresh Ed25519 public key (OpenSSH format), made for this run only.
            $pair = sodium_crypto_sign_keypair();
            $blob = pack('N', 11).'ssh-ed25519'.pack('N', 32).sodium_crypto_sign_publickey($pair);
            $key = app(SshKeys::class)->add($this->organization()->id, $this->user(), 'e2e-key', 'ssh-ed25519 '.base64_encode($blob).' e2e@example.invalid');
            [$machine] = app(Machines::class)->create($this->organization(), $this->user(), ['name' => 'e2e-vm', 'region_id' => $region->id, 'image_id' => (string) $image?->id,
                'size_id' => (string) $plan?->id, 'ssh_key_id' => $key->id, 'public_ipv4' => false, 'billing_cycle' => 'hourly', 'network_id' => null, 'project_id' => $project(),
                'boot_disk_gb' => max(config()->integer('platform.compute.min_boot_disk_gb'), (int) $image?->min_disk_gb)]);   // the smallest allowed
            $this->runDeferred();
            $this->machine = $this->until('the machine to run and be billed', fn (): ?Machine => ($m = app(Machines::class)->refresh($machine->refresh()))->billed_at !== null ? $m : null);

            return "{$this->machine()->name} ({$plan?->name}, {$image?->name})";
        });
        $this->step('A 10 GB volume is ready and billed', function () use ($region, $project): string {
            $volume = app(Volumes::class)->create($this->organization(), $this->user(), ['name' => 'e2e-data', 'region_id' => $region->id, 'size_gb' => 10, 'billing_cycle' => 'hourly',
                'virtual_machine_id' => null, 'project_id' => $project()]);
            $this->runDeferred();
            $this->volume = $this->until('the volume to be billed', fn (): ?Volume => ($v = app(Volumes::class)->refresh($volume->refresh()))->billed_at !== null ? $v : null);

            return "{$this->volume()->name}, {$this->volume()->size_gb} GB";
        });
        $this->step('A Kubernetes cluster runs, its fee, IP, nodes and disks billed', function () use ($region, $plan, $project): string {
            $version = KubernetesVersion::query()->offered()->where('connection_id', $region->connection_id)->firstOrFail();
            $cluster = app(Clusters::class)->create($this->organization(), $this->user(), ['name' => 'e2e-k8s', 'region_id' => $region->id, 'kubernetes_version_id' => $version->id,
                'size_id' => (string) $plan?->id, 'workers' => 1, 'ha' => false, 'project_id' => $project()]);
            $this->runDeferred();
            $this->cluster = $this->until('the cluster and its nodes to be billed', function () use ($cluster): ?KubernetesCluster {
                $c = app(ClusterSync::class)->refresh($cluster->refresh());

                return $c->billed_at !== null && $c->nodes()->count() === 2 && $c->nodes()->whereNull('billed_at')->doesntExist() ? $c : null;
            });

            return "{$this->cluster()->name}, 2 nodes";
        });
        $bucketOffered = CloudService::offered(Buckets::SERVICE) && app(Buckets::class)->objectStore($region) !== null;
        $this->step('A bucket is ready, with its S3 keys'.($bucketOffered ? '' : ' (skipped: object storage not offered)'), function () use ($region, $project, $bucketOffered): string {
            if (! $bucketOffered) {
                return 'not offered here';
            }
            $bucket = app(Buckets::class)->create($this->organization(), $this->user(), ['name' => 'e2e-'.Str::lower(Str::random(10)), 'region_id' => $region->id, 'quota_gb' => 5,
                'policy' => 'private', 'versioning' => false, 'project_id' => $project()]);
            $this->runDeferred();
            $this->bucket = $this->until('the bucket to be ready', fn (): ?Bucket => ($b = app(Buckets::class)->refresh($bucket->refresh()))->status === 'ready' ? $b : null);
            $keys = app(Buckets::class)->credentials($this->bucket);

            return "{$this->bucket->name} at {$keys['endpoint']}, keys given";
        });
        $this->step('CloudBill has every resource, active', function () use ($cloudBill): string {
            $active = collect($this->resources($cloudBill, $this->organization()->id))->where('status', 'active');
            $expected = ['compute.instance' => 1 + 2, 'storage.volume' => 1 + ($this->machine()->boot_disk_gb !== null ? 1 : 0) + ($this->cluster()->disk_price_reference !== null ? 2 : 0),
                'network.ip_address' => $this->cluster()->ip_price_reference !== null ? 1 : 0];
            foreach ($expected as $type => $count) {
                $found = $active->where('external_resource_type', $type)->count();
                if ($found < $count) {
                    throw new RuntimeException("{$type}: {$found} active, expected at least {$count}.");
                }
            }

            return $active->count().' active ('.$active->countBy('external_resource_type')->map(fn (int $n, string $t): string => "{$t} {$n}")->implode(', ').')';
        });

        if (! $this->option('keep') && $this->machine !== null && $this->volume !== null && $this->cluster !== null) {
            $this->step('Deleted: the machine, volume and cluster end in CloudBill', function () use ($cloudBill): string {
                app(Clusters::class)->act($this->cluster(), 'delete', $this->user());
                app(Machines::class)->act($this->machine(), 'destroy', $this->user());
                app(Volumes::class)->delete($this->volume());
                if ($this->bucket !== null) {
                    app(Buckets::class)->delete($this->bucket);
                }
                $this->until('everything to end in CloudBill', function () use ($cloudBill): ?bool {
                    app(ClusterSync::class)->refresh($this->cluster()->refresh());
                    app(Machines::class)->refresh($this->machine()->refresh());
                    app(Volumes::class)->refresh($this->volume()->refresh());

                    return collect($this->resources($cloudBill, $this->organization()->id))->where('status', 'active')->isEmpty() ? true : null;
                });

                return 'nothing active';
            });
        }

        $this->newLine();
        $this->failures === 0 ? $this->components->info('The journey passed.') : $this->components->error("{$this->failures} step(s) failed.");

        return $this->failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function user(): User
    {
        return $this->user ?? throw new RuntimeException('No user yet.');
    }

    private function organization(): Organization
    {
        return $this->organization ?? throw new RuntimeException('No organization yet.');
    }

    private function profile(): BillingProfile
    {
        return $this->profile ?? throw new RuntimeException('No billing profile yet.');
    }

    private function machine(): Machine
    {
        return $this->machine ?? throw new RuntimeException('No machine yet.');
    }

    private function volume(): Volume
    {
        return $this->volume ?? throw new RuntimeException('No volume yet.');
    }

    private function cluster(): KubernetesCluster
    {
        return $this->cluster ?? throw new RuntimeException('No cluster yet.');
    }

    /** Runs a step unless one failed before (later steps need earlier ones); prints ✓ or ✗ with what happened. */
    private function step(string $name, Closure $work): void
    {
        if ($this->failures > 0) {
            $this->line("  <fg=gray>– {$name} (skipped)</>");

            return;
        }
        $start = microtime(true);
        try {
            $detail = $work();
            $this->line(sprintf('  <fg=green>✓</> %s <fg=gray>— %s · %.1f s</>', $name, $detail, microtime(true) - $start));
        } catch (Throwable $e) {
            $this->failures++;
            $this->line(sprintf('  <fg=red>✗ %s</> — %s', $name, $e->getMessage()));
        }
    }

    /**
     * Waits (up to 90 s) for a condition, as the scheduler's sync would bring it about.
     *
     * @template T
     *
     * @param  Closure(): (T|null)  $check
     * @return T
     */
    private function until(string $what, Closure $check): mixed
    {
        $deadline = microtime(true) + 90;
        do {
            $result = $check();
            if ($result !== null) {
                return $result;
            }
            sleep(2);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Timed out waiting for {$what}.");
    }

    /** Cloud work the portal does after answering (Laravel's defer), done now: a console command answers no one. */
    private function runDeferred(): void
    {
        app(DeferredCallbackCollection::class)->invoke();
    }

    /** @return list<array<string, mixed>> the organization's billable resources in CloudBill */
    private function resources(CloudBillClient $cloudBill, string $organizationId): array
    {
        return array_values((array) ($cloudBill->get('resources', ['filter' => ['customer_reference' => $organizationId], 'limit' => 100])['data'] ?? []));
    }
}
