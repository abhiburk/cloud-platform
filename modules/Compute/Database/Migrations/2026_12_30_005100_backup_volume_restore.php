<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restoring one disk of a backup as a new volume attached to a machine (CloudStack restoreVolumeFromBackupAndAttachToVM):
 * the machine it goes to while the job runs. The simulator keeps each backup's disks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->foreignUuid('restore_to_machine_id')->nullable()->constrained('machines')->nullOnDelete();
        });
        Schema::table('sim_backups', function (Blueprint $table): void {
            $table->jsonb('volumes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_backups', fn (Blueprint $table) => $table->dropColumn('volumes'));
        Schema::table('backups', fn (Blueprint $table) => $table->dropConstrainedForeignId('restore_to_machine_id'));
    }
};
