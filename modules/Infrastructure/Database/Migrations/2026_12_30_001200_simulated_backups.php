<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's machine backups and the backup offering each machine follows (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->string('backup_offering_id', 100)->nullable();
            $table->string('backup_interval', 10)->nullable();
        });
        Schema::create('sim_backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('virtual_machine_id')->constrained('sim_virtual_machines')->cascadeOnDelete();
            $table->unsignedInteger('size_gb');
            $table->string('state', 10);   // BackingUp | BackedUp | Error | Removed
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_backups');
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->dropColumn(['backup_offering_id', 'backup_interval']);
        });
    }
};
