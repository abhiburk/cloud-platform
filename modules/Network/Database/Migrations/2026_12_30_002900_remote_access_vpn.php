<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remote access VPN (as CloudStack): L2TP/IPsec on a network's or VPC's source NAT address, for the organization's VPN
 * users (kept by CloudStack per account; the portal never keeps their passwords). Networks and VPCs record the cloud
 * account that owns them: remote access VPN needs the organization's own (docs/NETWORKING.md, accounts).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['networks', 'vpcs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('provider_account', 100)->nullable();   // null: made in the connection's account, before per-organization accounts
            });
        }
        Schema::create('remote_access_vpns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('network_id')->nullable()->constrained('networks')->cascadeOnDelete();
            $table->foreignUuid('vpc_id')->nullable()->constrained('vpcs')->cascadeOnDelete();
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('provider_ip_id', 100);
            $table->string('public_ip', 45)->nullable();
            $table->string('ip_range', 40)->nullable();
            $table->text('preshared_key')->nullable();   // encrypted
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->jsonb('price_reference')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('vpn_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->string('username', 64);
            $table->string('status', 12);   // adding | active | removing | removed | failed
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_users');
        Schema::dropIfExists('remote_access_vpns');
        foreach (['networks', 'vpcs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('provider_account');
            });
        }
    }
};
