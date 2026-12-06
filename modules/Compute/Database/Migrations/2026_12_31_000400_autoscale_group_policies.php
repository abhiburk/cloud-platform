<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autoscale groups as CloudStack's form has them: any number of scale-up and scale-down policies with conditions on any
 * counter, a polling interval, an expunge grace period, SSH keys, affinity groups and user data; the load balancer is
 * chosen (kept when the group goes). The two fixed rules become policies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoscale_groups', function (Blueprint $t): void {
            $t->jsonb('policies')->nullable();   // [{action, name, duration_seconds, quiet_seconds, conditions: [{counter_id, counter_name, operator, threshold}]}]
            $t->unsignedInteger('interval_seconds')->default(30);
            $t->unsignedInteger('expunge_grace_seconds')->default(30);
            $t->jsonb('ssh_key_ids')->nullable();
            $t->jsonb('affinity_group_ids')->nullable();
            $t->text('user_data')->nullable();
            $t->boolean('owns_load_balancer')->default(false);
            foreach (['scale_up_metric', 'scale_up_threshold', 'scale_up_minutes', 'scale_down_metric', 'scale_down_threshold', 'scale_down_minutes'] as $c) {
                $t->string($c, 10)->nullable()->change();
            }
        });
        // Groups made before: their two rules as policies, and they made their own load balancer.
        foreach (DB::table('autoscale_groups')->whereNull('policies')->get() as $g) {
            $policy = static fn (string $action, ?string $metric, mixed $threshold, mixed $minutes, string $op): array => ['action' => $action, 'name' => "{$g->name}-".strtolower($action),
                'duration_seconds' => (int) $minutes * 60, 'quiet_seconds' => 300, 'conditions' => [['counter_id' => '', 'counter_name' => $metric === 'memory' ? 'VM Memory - average percentage' : 'VM CPU - average percentage',
                    'operator' => $op, 'threshold' => (int) $threshold]]];
            DB::table('autoscale_groups')->where('id', $g->id)->update(['owns_load_balancer' => true, 'policies' => json_encode([
                $policy('ScaleUp', $g->scale_up_metric, $g->scale_up_threshold, $g->scale_up_minutes, 'GT'), $policy('ScaleDown', $g->scale_down_metric, $g->scale_down_threshold, $g->scale_down_minutes, 'LT')])]);
        }
    }

    public function down(): void
    {
        Schema::table('autoscale_groups', fn (Blueprint $t) => $t->dropColumn(['policies', 'interval_seconds', 'expunge_grace_seconds', 'ssh_key_ids', 'affinity_group_ids', 'user_data', 'owns_load_balancer']));
    }
};
