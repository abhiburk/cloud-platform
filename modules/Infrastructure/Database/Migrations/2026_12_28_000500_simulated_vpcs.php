<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's VPCs; its tiers are networks with a vpc_id (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_vpcs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('zone_id')->constrained('sim_zones')->cascadeOnDelete();
            $table->string('offering_id', 100);
            $table->string('name');
            $table->string('cidr', 18);
            $table->string('state', 20);   // Creating | Enabled | Inactive (deleted)
            $table->string('source_nat_ip', 45)->nullable();
            $table->timestampsTz();
        });
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->uuid('vpc_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->dropColumn('vpc_id');
        });
        Schema::dropIfExists('sim_vpcs');
    }
};
