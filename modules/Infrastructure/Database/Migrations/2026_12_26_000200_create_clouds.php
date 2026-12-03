<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Cloud connections (docs/ADMIN_PLAN.md §3): each region runs on one. Credentials are encrypted by the model and never
 * shown again. An installation that already has regions gets its existing (configured) cloud as the first connection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clouds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 100)->unique();
            $table->string('type', 20);                 // simulated, cloudstack, openstack, proxmox
            $table->string('endpoint', 500)->nullable();
            $table->text('credentials')->nullable();    // encrypted JSON
            $table->string('status', 20)->default('unchecked');   // unchecked, connected, error, unsupported
            $table->text('last_error')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->timestampsTz();
        });

        $configured = (string) config('infrastructure.provider', 'simulated');
        if (DB::table('catalog_regions')->exists()) {
            DB::table('clouds')->insert(['id' => (string) Str::uuid7(), 'name' => $configured === 'simulated' ? 'Simulated CloudStack' : ucfirst($configured),
                'type' => $configured, 'status' => 'unchecked', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clouds');
    }
};
