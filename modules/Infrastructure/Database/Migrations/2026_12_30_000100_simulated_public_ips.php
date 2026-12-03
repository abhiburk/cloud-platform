<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's public IPs on networks (static NAT to a machine) and their firewall rules (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_public_ips', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('network_id')->constrained('sim_networks')->cascadeOnDelete();
            $table->string('address', 45);
            $table->string('state', 20);   // Allocating | Allocated | Released
            $table->uuid('virtual_machine_id')->nullable();   // static NAT
            $table->timestampsTz();
        });
        Schema::create('sim_firewall_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('public_ip_id')->constrained('sim_public_ips')->cascadeOnDelete();
            $table->string('protocol', 4);
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->text('cidrs');
            $table->string('state', 10);   // Add | Active | Revoked
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_firewall_rules');
        Schema::dropIfExists('sim_public_ips');
    }
};
