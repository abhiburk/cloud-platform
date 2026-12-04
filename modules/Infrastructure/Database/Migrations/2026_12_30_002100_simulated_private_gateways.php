<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's VPC private gateways (on another network of the account) and their static routes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_private_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('vpc_id')->constrained('sim_vpcs')->cascadeOnDelete();
            $table->uuid('network_id');
            $table->string('ip_address', 45);
            $table->string('gateway', 45);
            $table->string('netmask', 45);
            $table->boolean('source_nat')->default(false);
            $table->uuid('acl_list_id')->nullable();
            $table->string('state', 10);   // Add | Ready | Removed
            $table->timestampsTz();
        });
        Schema::create('sim_static_routes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('gateway_id')->constrained('sim_private_gateways')->cascadeOnDelete();
            $table->string('cidr', 18);
            $table->string('state', 10);   // Add | Active | Removed
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_static_routes');
        Schema::dropIfExists('sim_private_gateways');
    }
};
