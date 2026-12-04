<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Machine schedules (as CloudStack's VM schedules): an action at times given by a cron expression in a time zone,
 * between an optional start and end. Run by the portal (platform:machines:schedules), so its state and billing rules hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->string('action', 12);   // start | stop | force_stop | reboot
            $table->string('cron', 100);
            $table->string('timezone', 64);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('description', 200)->nullable();
            $table->timestampTz('next_run_at')->nullable();
            $table->timestampTz('last_run_at')->nullable();
            $table->string('last_result', 300)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['enabled', 'next_run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_schedules');
    }
};
