<?php

declare(strict_types=1);

namespace Modules\Quotas\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;

/**
 * Tells an organization's admins when it uses 80 % and then all of a limit in total, once each; falling back below a
 * level re-arms it. Inbox only for 80 %, inbox and email at 100 %.
 */
final readonly class QuotaAlerts
{
    public const array LEVELS = [100, 80];

    public function __construct(private Quotas $quotas, private Notifier $notifier) {}

    /** @return int notices sent */
    public function run(): int
    {
        $sent = 0;
        // shortcut: every open organization is counted each run (fine for thousands); keep a usage table when that grows.
        foreach (Organization::query()->whereNull('closed_at')->cursor() as $organization) {
            $sent += $this->check($organization);
        }

        return $sent;
    }

    public function check(Organization $organization): int
    {
        $sent = 0;
        $alerted = DB::table('quota_alerts')->where('organization_id', $organization->id)->get()->groupBy('resource');
        foreach ($this->quotas->usage($organization->id) as $r) {
            $limit = $r['limit'];
            $level = $limit === null || $limit === 0 ? 0 : (int) (collect(self::LEVELS)->first(fn (int $l): bool => $limit * $l <= $r['used'] * 100) ?? 0);
            $had = $alerted->get($r['key'], collect())->pluck('level')->map(fn ($l): int => (int) $l)->all();
            // Below a level again: re-armed.
            DB::table('quota_alerts')->where('organization_id', $organization->id)->where('resource', $r['key'])->where('level', '>', $level)->delete();
            if ($level === 0 || in_array($level, $had, true)) {
                continue;
            }
            DB::table('quota_alerts')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organization->id, 'resource' => $r['key'], 'level' => $level, 'sent_at' => now()]);
            $full = $level === 100;
            $this->notifier->toMembers($organization, new PortalMessage(Category::Resources,
                $full ? "You have reached your limit of {$limit} ".Str::lower($r['label']) : "You are using {$r['used']} of your {$limit} ".Str::lower($r['label']),
                $full ? 'Nothing more can be added until something is removed or the limit is raised. Ask for more under Organization → Limits.'
                    : 'Ask for a higher limit under Organization → Limits before you need it.',
                '/organization/limits', $full ? 'warning' : 'info', $organization->id, $full, template: 'quota.near_limit',
                vars: ['resource' => Str::lower($r['label']), 'used' => $r['used'], 'limit' => $limit]), Permission::UpdateOrganization);
            $sent++;
        }

        return $sent;
    }
}
