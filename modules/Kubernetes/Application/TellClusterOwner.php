<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use App\Models\User;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;

/** Tells whoever created a cluster when it is ready, or when creating it failed (docs/KUBERNETES.md). */
final readonly class TellClusterOwner
{
    public function __construct(private Notifier $notifier) {}

    public function handle(ClusterActionFinished $event): void
    {
        $cluster = $event->cluster;
        $user = $cluster->created_by === null ? null : User::query()->find($cluster->created_by);
        if ($user === null || $event->action !== 'create') {
            return;
        }
        $nodes = $cluster->control_nodes + $cluster->workers;
        $this->notifier->toUser($user, $event->ok
            ? new PortalMessage(Category::Resources, "Cluster {$cluster->name} is ready", "Your Kubernetes cluster with {$nodes} nodes is running.", "/kubernetes/{$cluster->id}", 'success',
                $cluster->organization_id, template: 'kubernetes.ready', vars: ['cluster' => $cluster->name, 'nodes' => (string) $nodes])
            : new PortalMessage(Category::Resources, "Couldn't create cluster {$cluster->name}", (string) $event->error, '/kubernetes', 'danger', $cluster->organization_id,
                template: 'kubernetes.failed', vars: ['cluster' => $cluster->name, 'error' => (string) $event->error]));
    }
}
