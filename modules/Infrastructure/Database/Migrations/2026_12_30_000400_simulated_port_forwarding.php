<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's port forwarding rules: public ports of an IP → private ports of a machine (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_port_forwarding_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('public_ip_id')->constrained('sim_public_ips')->cascadeOnDelete();
            $table->uuid('virtual_machine_id');
            $table->string('protocol', 3);
            $table->unsignedInteger('public_start');
            $table->unsignedInteger('public_end');
            $table->unsignedInteger('private_start');
            $table->unsignedInteger('private_end');
            $table->string('state', 10);   // Add | Active | Revoked
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_port_forwarding_rules');
    }
};
