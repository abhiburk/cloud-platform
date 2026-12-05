<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Domain;

/** A cluster's state in the portal (CloudStack's states mapped). */
enum ClusterStatus: string
{
    case Provisioning = 'provisioning';
    case Running = 'running';
    case Stopping = 'stopping';
    case Stopped = 'stopped';
    case Starting = 'starting';
    case Scaling = 'scaling';
    case Upgrading = 'upgrading';
    case Deleting = 'deleting';
    case Deleted = 'deleted';
    case Failed = 'failed';
    case Alert = 'alert';

    /** CloudStack's cluster state (Created, Starting, Running, Stopping, Stopped, Scaling, Upgrading, Alert, Recovering, Error, Destroying, Destroyed…). */
    public static function fromCloud(string $state): self
    {
        return match (strtolower($state)) {
            'running' => self::Running, 'stopped' => self::Stopped, 'stopping' => self::Stopping, 'starting', 'created' => self::Starting,
            'scaling' => self::Scaling, 'upgrading' => self::Upgrading, 'destroying' => self::Deleting, 'destroyed', 'expunging' => self::Deleted,
            'error' => self::Failed, default => self::Alert,   // Alert, Recovering…: needs a look
        };
    }

    public function busy(): bool
    {
        return in_array($this, [self::Provisioning, self::Stopping, self::Starting, self::Scaling, self::Upgrading, self::Deleting], true);
    }
}
