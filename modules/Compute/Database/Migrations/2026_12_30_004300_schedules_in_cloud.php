<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Machine schedules live in the cloud (CloudStack's VM schedules run them): their id there, and whether a start
 * schedule is held off while the account isn't ready for service. The simulated cloud keeps them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_schedules', function (Blueprint $table): void {
            $table->string('provider_schedule_id', 100)->nullable();
            $table->boolean('held')->default(false);   // a start schedule switched off in the cloud while the account is restricted
        });
        Schema::create('sim_vm_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('virtual_machine_id');
            $table->string('action', 16);
            $table->string('schedule', 100);
            $table->string('timezone', 64);
            $table->string('start_date', 19)->nullable();
            $table->string('end_date', 19)->nullable();
            $table->boolean('enabled');
            $table->string('description', 200)->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vm_schedules');
        Schema::table('machine_schedules', function (Blueprint $table): void {
            $table->dropColumn(['provider_schedule_id', 'held']);
        });
    }
};
