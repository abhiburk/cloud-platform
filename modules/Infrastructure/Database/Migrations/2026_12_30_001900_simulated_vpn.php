<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's site-to-site VPN: a gateway per VPC, customer gateways, and connections between them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_vpn_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('vpc_id')->constrained('sim_vpcs')->cascadeOnDelete();
            $table->string('public_ip', 45);
            $table->string('state', 10);   // Add | Active | Removed
            $table->timestampsTz();
        });
        Schema::create('sim_vpn_customer_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('gateway', 45);
            $table->text('cidrs');
            $table->string('state', 10);   // Add | Active | Removed
            $table->timestampsTz();
        });
        Schema::create('sim_vpn_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('gateway_id')->constrained('sim_vpn_gateways')->cascadeOnDelete();
            $table->foreignUuid('customer_gateway_id')->constrained('sim_vpn_customer_gateways')->cascadeOnDelete();
            $table->boolean('passive')->default(false);
            $table->string('state', 12);   // Pending | Connected | Disconnected | Error | Removed
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vpn_connections');
        Schema::dropIfExists('sim_vpn_customer_gateways');
        Schema::dropIfExists('sim_vpn_gateways');
    }
};
