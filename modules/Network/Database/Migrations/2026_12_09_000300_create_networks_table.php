<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isolated guest networks (docs/NETWORKING.md): an organization's private range in one region, served by a virtual
 * router. Allocated until its first machine implements it; billed from then until it is deleted (implemented_at,
 * billed_at, removed_at, billing_ended_at, as for machines and volumes). Machines record the network they joined.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('networks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 63);
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->foreignUuid('offering_id')->constrained('catalog_network_offerings')->restrictOnDelete();
            $table->string('cidr', 18);
            $table->string('gateway', 15);
            $table->string('billing_cycle', 20);
            $table->jsonb('price_reference');
            $table->string('status', 20);
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_network_id', 100)->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('source_nat_ip', 45)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('implemented_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE networks ADD CONSTRAINT networks_status_chk CHECK (status IN ('allocated','implemented','deleting','deleted'))");
        DB::statement("ALTER TABLE networks ADD CONSTRAINT networks_billing_cycle_chk CHECK (billing_cycle IN ('hourly','monthly','annual'))");
        DB::statement("CREATE UNIQUE INDEX networks_live_name ON networks (organization_id, name) WHERE status <> 'deleted'");

        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('network_id')->nullable()->constrained('networks')->restrictOnDelete();
        });
        Schema::table('compute_limits', function (Blueprint $table): void {
            $table->unsignedInteger('max_networks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compute_limits', function (Blueprint $table): void {
            $table->dropColumn('max_networks');
        });
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('network_id');
        });
        Schema::dropIfExists('networks');
    }
};
