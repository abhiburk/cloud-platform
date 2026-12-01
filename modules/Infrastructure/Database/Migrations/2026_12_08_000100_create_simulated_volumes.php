<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated CloudStack's data disks, and jobs that work on them (resource_id). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_volumes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('state', 20);
            $table->foreignUuid('zone_id')->constrained('sim_zones');
            $table->unsignedInteger('size_gb');
            $table->foreignUuid('virtual_machine_id')->nullable()->constrained('sim_virtual_machines');
            $table->unsignedSmallInteger('device_id')->nullable();
            $table->timestampsTz();
        });
        Schema::table('sim_async_jobs', function (Blueprint $table): void {
            $table->uuid('resource_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_async_jobs', function (Blueprint $table): void {
            $table->dropColumn('resource_id');
        });
        Schema::dropIfExists('sim_volumes');
    }
};
