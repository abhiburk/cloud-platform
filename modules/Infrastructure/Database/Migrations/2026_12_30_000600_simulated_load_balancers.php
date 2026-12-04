<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's load balancers on public IPs and the machines behind them (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_load_balancers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('public_ip_id')->constrained('sim_public_ips')->cascadeOnDelete();
            $table->string('name');
            $table->string('algorithm', 10);
            $table->string('protocol', 3);
            $table->unsignedInteger('public_port');
            $table->unsignedInteger('private_port');
            $table->string('state', 10);   // Add | Active | Revoked
            $table->timestampsTz();
        });
        Schema::create('sim_load_balancer_members', function (Blueprint $table): void {
            $table->foreignUuid('load_balancer_id')->constrained('sim_load_balancers')->cascadeOnDelete();
            $table->uuid('virtual_machine_id');
            $table->primary(['load_balancer_id', 'virtual_machine_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_load_balancer_members');
        Schema::dropIfExists('sim_load_balancers');
    }
};
