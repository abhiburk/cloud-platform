<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Console;

use Illuminate\Console\Command;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Application\KubernetesBilling;
use Modules\Kubernetes\Application\KubernetesVersions;

/** Keeps clusters in step with the cloud (every minute); with --versions, also the versions each cloud runs. */
final class SyncKubernetesCommand extends Command
{
    protected $signature = 'platform:kubernetes:sync {--versions : Also sync the Kubernetes versions from each connection}';

    protected $description = 'Follow Kubernetes clusters (jobs, state, nodes) and, with --versions, the versions the clouds run';

    public function handle(ClusterSync $clusters, KubernetesVersions $versions, KubernetesBilling $billing): int
    {
        if ($this->option('versions')) {
            $this->info($versions->syncAll().' version(s) known.');
        }
        $this->info($clusters->refreshAll().' cluster(s) looked at.');
        $this->info($billing->syncAll().' cluster(s) with billing to send.');   // retries what CloudBill didn't take

        return self::SUCCESS;
    }
}
