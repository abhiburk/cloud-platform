<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's accounts (one per organization) and who owns what it creates. */
return new class extends Migration
{
    private const array OWNED = ['sim_virtual_machines', 'sim_volumes', 'sim_networks', 'sim_vpcs', 'sim_public_ips', 'sim_vpn_customer_gateways'];

    public function up(): void
    {
        Schema::create('sim_accounts', function (Blueprint $table): void {
            $table->string('name', 100)->primary();
            $table->timestampsTz();
        });
        foreach (self::OWNED as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('account', 100)->nullable();   // null: the connection's own account
            });
        }
    }

    public function down(): void
    {
        foreach (self::OWNED as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('account');
            });
        }
        Schema::dropIfExists('sim_accounts');
    }
};
