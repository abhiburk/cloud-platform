<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a cluster is billed at (CloudBill price references, hourly) and when each part was registered and ended. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $t): void {
            $t->jsonb('price_reference')->nullable();        // the cluster fee; null: free
            $t->jsonb('node_price_reference')->nullable();   // each node, as a machine on the cluster's plan
            $t->jsonb('disk_price_reference')->nullable();   // each node's disk (per GB); null: in the plan
            $t->jsonb('ip_price_reference')->nullable();     // the cluster's public IP; null: free
            $t->timestampTz('billed_at')->nullable();
            $t->timestampTz('billing_ended_at')->nullable();
        });
        Schema::table('kubernetes_nodes', function (Blueprint $t): void {
            $t->jsonb('price_reference')->nullable();        // what the node is billed at now (follows the cluster's plan)
            $t->timestampTz('billed_at')->nullable();
            $t->timestampTz('billing_ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kubernetes_clusters', fn (Blueprint $t) => $t->dropColumn(['price_reference', 'node_price_reference', 'disk_price_reference', 'ip_price_reference', 'billed_at', 'billing_ended_at']));
        Schema::table('kubernetes_nodes', fn (Blueprint $t) => $t->dropColumn(['price_reference', 'billed_at', 'billing_ended_at']));
    }
};
