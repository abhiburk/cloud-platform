<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring snapshots (CloudStack snapshot policies): a volume's schedules, one per interval; the snapshots CloudStack
 * takes for them are recorded (snapshots.schedule_id) and billed like manual ones. Simulated too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('snapshot_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('volume_id')->constrained('volumes')->restrictOnDelete();
            $table->string('interval', 8);        // hourly | daily | weekly | monthly
            $table->unsignedSmallInteger('minute');
            $table->unsignedSmallInteger('hour')->nullable();
            $table->unsignedSmallInteger('day')->nullable();   // weekly: 1 (Sunday)–7; monthly: 1–28
            $table->string('timezone', 64);
            $table->unsignedSmallInteger('keep');
            $table->string('status', 10);         // active | deleted
            $table->string('provider_policy_id', 100);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::table('snapshots', function (Blueprint $table): void {
            $table->foreignUuid('schedule_id')->nullable()->constrained('snapshot_schedules')->nullOnDelete();
        });
        Schema::create('sim_snapshot_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('volume_id');
            $table->string('interval', 8);
            $table->unsignedSmallInteger('max_snaps');
            $table->timestampTz('next_run_at');
            $table->timestampsTz();
        });
        Schema::table('sim_snapshots', function (Blueprint $table): void {
            $table->string('interval', 8)->nullable();   // a recurring snapshot's policy interval (null: manual)
        });
    }

    public function down(): void
    {
        Schema::table('sim_snapshots', fn (Blueprint $table) => $table->dropColumn('interval'));
        Schema::dropIfExists('sim_snapshot_policies');
        Schema::table('snapshots', fn (Blueprint $table) => $table->dropConstrainedForeignId('schedule_id'));
        Schema::dropIfExists('snapshot_schedules');
    }
};
