<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated CloudStack's network offerings and isolated guest networks; machines join one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_network_offerings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 60)->unique();
            $table->string('name');
            $table->string('description', 500);
            $table->jsonb('services');
            $table->boolean('egress_default_allow');
            $table->timestampsTz();
        });
        Schema::create('sim_networks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('zone_id')->constrained('sim_zones');
            $table->foreignUuid('offering_id')->constrained('sim_network_offerings');
            $table->string('name');
            $table->string('cidr', 18);
            $table->string('gateway', 15);
            $table->string('state', 20);
            $table->string('source_nat_ip', 15)->nullable();
            $table->timestampsTz();
        });
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->foreignUuid('network_id')->nullable()->constrained('sim_networks');
        });
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('network_id');
        });
        Schema::dropIfExists('sim_networks');
        Schema::dropIfExists('sim_network_offerings');
    }
};
