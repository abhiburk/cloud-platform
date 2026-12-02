<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Machine snapshots (CloudStack VM snapshots, disk-only) next to volume snapshots: one of the two is set. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('snapshots', function (Blueprint $table): void {
            $table->string('kind', 10)->default('volume');   // volume | machine
            $table->foreignUuid('machine_id')->nullable()->constrained('machines');
            $table->uuid('volume_id')->nullable()->change();
            $table->index(['machine_id', 'status']);
            $table->index(['organization_id', 'kind', 'created_at']);
        });
        DB::statement("ALTER TABLE snapshots ADD CONSTRAINT snapshots_subject_chk CHECK ((kind = 'volume' AND volume_id IS NOT NULL AND machine_id IS NULL) OR (kind = 'machine' AND machine_id IS NOT NULL AND volume_id IS NULL))");
        Schema::create('sim_vm_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('virtual_machine_id')->constrained('sim_virtual_machines');
            $table->string('name');
            $table->string('state', 20);   // Creating, Ready, Reverting, Error, Expunging, Removed
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vm_snapshots');
        DB::statement('ALTER TABLE snapshots DROP CONSTRAINT snapshots_subject_chk');
        Schema::table('snapshots', function (Blueprint $table): void {
            $table->dropIndex(['machine_id', 'status']);
            $table->dropIndex(['organization_id', 'kind', 'created_at']);
            $table->dropConstrainedForeignId('machine_id');
            $table->dropColumn('kind');
        });
    }
};
