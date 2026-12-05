<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\Organizations\Domain\Activity;

/**
 * Records what people do in an organization (docs: Organization → Activity): an item created, changed or deleted by a
 * signed-in member, an API token or staff acting as a customer. Background work (syncs, schedules, CloudBill) isn't
 * a person and isn't recorded. Values are kept for plain fields only; secrets and bookkeeping never.
 */
final class ActivityLog
{
    /** Model => the name people know it by. */
    private const array SUBJECTS = [
        'Modules\\Compute\\Domain\\Machine' => 'machine', 'Modules\\Compute\\Domain\\MachineAddon' => 'add-on', 'Modules\\Compute\\Domain\\Backup' => 'backup',
        'Modules\\Compute\\Domain\\SshKey' => 'SSH key', 'Modules\\Compute\\Domain\\AffinityGroup' => 'affinity group',
        'Modules\\Storage\\Domain\\Volume' => 'volume', 'Modules\\Storage\\Domain\\Snapshot' => 'snapshot', 'Modules\\Storage\\Domain\\SnapshotSchedule' => 'snapshot schedule',
        'Modules\\Catalog\\Domain\\Image' => 'image',
        'Modules\\Network\\Domain\\Network' => 'network', 'Modules\\Network\\Domain\\Vpc' => 'VPC', 'Modules\\Network\\Domain\\PublicIp' => 'public IP',
        'Modules\\Network\\Domain\\LoadBalancer' => 'load balancer', 'Modules\\Network\\Domain\\FirewallRule' => 'firewall rule', 'Modules\\Network\\Domain\\PortForwardingRule' => 'port forwarding rule',
        'Modules\\Network\\Domain\\EgressRule' => 'egress rule', 'Modules\\Network\\Domain\\SecurityGroup' => 'security group', 'Modules\\Network\\Domain\\NetworkAclList' => 'network ACL',
        'Modules\\Network\\Domain\\NetworkAclRule' => 'network ACL rule', 'Modules\\Network\\Domain\\VpnGateway' => 'VPN gateway', 'Modules\\Network\\Domain\\VpnConnection' => 'VPN connection',
        'Modules\\Network\\Domain\\VpnUser' => 'VPN user', 'Modules\\Network\\Domain\\VpnCustomerGateway' => 'VPN customer gateway', 'Modules\\Network\\Domain\\RemoteAccessVpn' => 'remote access VPN',
        'Modules\\Network\\Domain\\PrivateGateway' => 'private gateway', 'Modules\\Network\\Domain\\StaticRoute' => 'static route',
        'Modules\\Organizations\\Domain\\Member' => 'member', 'Modules\\Organizations\\Domain\\Invitation' => 'invitation', 'Modules\\Organizations\\Domain\\Project' => 'project',
        'Modules\\Marketplace\\Domain\\ServiceSubscription' => 'account service', 'Modules\\Marketplace\\Domain\\ServiceOrder' => 'one-time service',
        'Modules\\Quotas\\Domain\\QuotaRequest' => 'limit request', 'Modules\\Support\\Domain\\Ticket' => 'ticket', 'Modules\\Billing\\Domain\\BillingProfile' => 'billing profile',
        PersonalAccessToken::class => 'API token',
    ];

    /** Fields whose old and new values are shown (others: only that they changed). */
    private const array SHOWN = ['name', 'status', 'role', 'cpu', 'memory_mb', 'size_gb', 'billing_cycle', 'description', 'cidr', 'protocol', 'start_port', 'end_port',
        'public_port', 'private_port', 'action', 'traffic_type', 'email', 'subject', 'priority', 'is_default', 'enabled', 'legal_name', 'resource', 'requested_limit'];

    /** Bookkeeping that is never "a change". */
    private const array NOISE = ['updated_at', 'created_at', 'last_used_at', 'last_synced_at', 'synced_at', 'last_checked_at', 'health', 'metrics', 'job_id', 'task', 'progress',
        'remember_token', 'notification_preferences', 'billed_at', 'billing_synced_at', 'tokenable_type', 'tokenable_id', 'abilities'];

    public static function register(): void
    {
        foreach (array_keys(self::SUBJECTS) as $model) {
            if (! class_exists($model)) {
                continue;
            }
            $model::created(static fn (Model $m) => self::record('created', $m));
            $model::updated(static fn (Model $m) => self::record('changed', $m));
            $model::deleted(static fn (Model $m) => self::record('deleted', $m));
        }
    }

    private static function record(string $action, Model $model): void
    {
        $actor = self::actor();
        $organization = $model->getAttribute('organization_id');
        if ($actor === null || ! is_string($organization) || $organization === '') {
            return;   // not a person (a job, a sync, the console), or not an organization's item
        }
        if ($action === 'changed' && $model->wasChanged('organization_id') && $model->getOriginal('organization_id') === null) {
            $action = 'created';   // made, then given its organization (API tokens)
        }
        $changes = [];
        if ($action === 'changed') {
            foreach (array_keys($model->getChanges()) as $key) {
                if (in_array($key, self::NOISE, true) || str_ends_with($key, '_at') && ! in_array($key, ['deleted_at'], true) || str_starts_with($key, 'provider_')) {
                    continue;
                }
                $secret = preg_match('/password|secret|token|private|key_hash|psk|credential/i', $key) === 1;
                $changes[$key] = $secret || ! in_array($key, self::SHOWN, true) ? [null, null] : [self::plain($model->getOriginal($key)), self::plain($model->getAttribute($key))];
            }
            if ($changes === []) {
                return;
            }
        }
        $a = $model->getAttributes();
        Activity::query()->create(['organization_id' => $organization, 'user_id' => $actor['user_id'], 'actor_type' => $actor['type'], 'actor_name' => mb_substr($actor['name'], 0, 200),
            'action' => $action, 'subject_type' => self::SUBJECTS[$model::class] ?? class_basename($model), 'subject_id' => (string) $model->getKey(),
            'subject_label' => mb_substr((string) ($a['name'] ?? $a['email'] ?? $a['subject'] ?? $a['ip_address'] ?? $a['cidr'] ?? $model->getKey()), 0, 200),
            'changes' => $changes, 'ip' => request()->ip()]);
    }

    /** @return array{type: 'user'|'token'|'staff', name: string, user_id: string|null}|null who did it, from the request */
    private static function actor(): ?array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }
        $user = auth('sanctum')->user() ?? auth('web')->user();
        if (! $user instanceof User) {
            return null;
        }
        $impersonation = app(Impersonation::class)->current(request());
        if ($impersonation !== null) {
            return ['type' => 'staff', 'name' => "{$impersonation['staff']} (staff, as {$user->name})", 'user_id' => $user->id];
        }
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            return ['type' => 'token', 'name' => "{$user->name} (API token “{$token->name}”)", 'user_id' => $user->id];
        }

        return ['type' => 'user', 'name' => $user->name, 'user_id' => $user->id];
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
            is_scalar($value) || $value === null => is_string($value) ? mb_substr($value, 0, 120) : $value,
            default => null,
        };
    }
}
