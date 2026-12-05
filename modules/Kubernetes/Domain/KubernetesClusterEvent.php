<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What happened to a cluster (its Activity tab): an action requested, and how it ended.
 *
 * @property string $id
 * @property string $kubernetes_cluster_id
 * @property string $action
 * @property 'requested'|'succeeded'|'failed' $outcome
 * @property string|null $message
 * @property string|null $user_id
 * @property CarbonImmutable $created_at
 */
final class KubernetesClusterEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public static function record(KubernetesCluster $cluster, string $action, string $outcome, ?string $message = null, ?string $userId = null): void
    {
        self::query()->create(['kubernetes_cluster_id' => $cluster->id, 'action' => $action, 'outcome' => $outcome, 'message' => $message === null ? null : mb_substr($message, 0, 500),
            'user_id' => $userId, 'created_at' => now()]);
    }
}
