<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * All of CloudStack's network kinds (docs/NETWORKING.md): network types are isolated, L2, shared or VPC. A customer's
 * network records its kind: isolated and L2 are their own; a VPC tier is in a VPC; a shared network is the provider's
 * (staff create it in the cloud), which every project using it has a record of, so its cloud ID is no longer unique.
 * An L2 network has no range or gateway (the customer addresses machines).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_network_offerings DROP CONSTRAINT catalog_network_offerings_kind_chk');
        DB::statement("ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_kind_chk CHECK (kind IN ('isolated','l2','shared','vpc'))");

        Schema::table('networks', function (Blueprint $table): void {
            $table->string('kind', 20)->default('isolated');
            $table->dropUnique(['provider_network_id']);
        });
        Schema::table('networks', function (Blueprint $table): void {
            $table->string('cidr', 18)->nullable()->change();
            $table->string('gateway', 15)->nullable()->change();
        });
        DB::table('networks')->whereNotNull('vpc_id')->update(['kind' => 'vpc_tier']);
        DB::statement("ALTER TABLE networks ADD CONSTRAINT networks_kind_chk CHECK (kind IN ('isolated','l2','vpc_tier','shared'))");
        DB::statement("CREATE UNIQUE INDEX networks_provider_network_id_own ON networks (provider_network_id) WHERE kind <> 'shared'");
        DB::statement("CREATE UNIQUE INDEX networks_shared_per_project ON networks (project_id, provider_network_id) WHERE kind = 'shared' AND status <> 'deleted'");

        // The simulated cloud: each zone has a shared network staff created (as CloudStack's "Shared" guest type).
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->string('guest_type', 20)->default('Isolated');
        });
    }

    public function down(): void
    {
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->dropColumn('guest_type');
        });
        DB::statement('DROP INDEX networks_shared_per_project');
        DB::statement('DROP INDEX networks_provider_network_id_own');
        DB::statement('ALTER TABLE networks DROP CONSTRAINT networks_kind_chk');
        Schema::table('networks', function (Blueprint $table): void {
            $table->dropColumn('kind');
            $table->unique('provider_network_id');
        });
    }
};
