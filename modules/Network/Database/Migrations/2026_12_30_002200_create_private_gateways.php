<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VPC private gateways (as CloudStack): the VPC gets an address on another network of the organization (an L2 or
 * isolated network in its region, outside any VPC) and static routes send chosen ranges through it. Free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('vpc_id')->constrained('vpcs')->cascadeOnDelete();
            $table->foreignUuid('network_id')->constrained('networks')->restrictOnDelete();
            $table->string('ip_address', 45);
            $table->string('gateway', 45);
            $table->string('netmask', 45);
            $table->boolean('source_nat')->default(false);
            $table->foreignUuid('acl_list_id')->nullable()->constrained('network_acl_lists')->nullOnDelete();
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('provider_gateway_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('static_routes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('private_gateway_id')->constrained('private_gateways')->cascadeOnDelete();
            $table->string('cidr', 18);
            $table->string('status', 12);   // adding | active | deleting | deleted | failed
            $table->string('provider_route_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('static_routes');
        Schema::dropIfExists('private_gateways');
    }
};
