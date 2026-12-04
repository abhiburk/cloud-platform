<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's remote access VPNs (on source NAT addresses) and VPN users (per account). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_remote_access_vpns', function (Blueprint $table): void {
            $table->string('public_ip_id', 100)->primary();
            $table->string('public_ip', 45);
            $table->string('account', 100)->nullable();
            $table->string('ip_range', 40);
            $table->string('preshared_key', 64);
            $table->string('state', 10);   // Added | Running | Removed
            $table->timestampsTz();
        });
        Schema::create('sim_vpn_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account', 100)->nullable();
            $table->string('username', 64);
            $table->string('state', 10);   // Add | Active | Revoke | Removed
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vpn_users');
        Schema::dropIfExists('sim_remote_access_vpns');
    }
};
