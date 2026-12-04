<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site-to-site VPN (as CloudStack): a VPC's VPN gateway, the customer's gateways (their side: address, networks,
 * pre-shared key kept encrypted, IPsec policies) and connections between them, billed per connection-hour when the
 * tenant prices it (Cloud services → Site-to-site VPN).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpn_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('vpc_id')->constrained('vpcs')->cascadeOnDelete();
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('public_ip', 45)->nullable();
            $table->string('provider_gateway_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
            $table->index(['vpc_id', 'status']);
        });
        Schema::create('vpn_customer_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->string('name', 63);
            $table->string('gateway', 45);
            $table->jsonb('cidrs');
            $table->text('preshared_key');   // encrypted
            $table->string('ike_policy', 100);
            $table->string('esp_policy', 100);
            $table->unsignedInteger('ike_lifetime');
            $table->unsignedInteger('esp_lifetime');
            $table->boolean('dead_peer_detection')->default(false);
            $table->string('ike_version', 5)->default('ike');
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('provider_customer_gateway_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('vpn_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('vpc_id')->constrained('vpcs')->cascadeOnDelete();
            $table->foreignUuid('vpn_gateway_id')->constrained('vpn_gateways')->restrictOnDelete();
            $table->foreignUuid('customer_gateway_id')->constrained('vpn_customer_gateways')->restrictOnDelete();
            $table->boolean('passive')->default(false);
            $table->string('status', 12);   // creating | pending | connected | disconnected | error | resetting | deleting | deleted | failed
            $table->string('provider_connection_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->jsonb('price_reference')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE vpn_customer_gateways ADD CONSTRAINT vpn_cgw_ike_version_chk CHECK (ike_version IN ('ike','ikev1','ikev2'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_connections');
        Schema::dropIfExists('vpn_customer_gateways');
        Schema::dropIfExists('vpn_gateways');
    }
};
