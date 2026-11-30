<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The simulated CloudStack's own state (design pack §5). It stands in for a real CloudStack and is never read by
 * other modules: they go through Modules\Infrastructure\Contracts\CloudProvider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_zones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('public_ip_prefix', 15);
            $table->timestampsTz();
        });
        Schema::create('sim_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('zone_id')->constrained('sim_zones')->cascadeOnDelete();
            $table->string('name');
            $table->string('os_family', 20);
            $table->unsignedInteger('min_disk_gb');
            $table->timestampsTz();
        });
        Schema::create('sim_compute_offerings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->unsignedSmallInteger('cpu');
            $table->unsignedInteger('memory_mb');
            $table->unsignedInteger('disk_gb');
            $table->timestampsTz();
        });
        Schema::create('sim_virtual_machines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('state', 20);
            $table->foreignUuid('zone_id')->constrained('sim_zones');
            $table->foreignUuid('template_id')->constrained('sim_templates');
            $table->foreignUuid('compute_offering_id')->constrained('sim_compute_offerings');
            $table->string('public_ip', 15)->nullable()->unique();
            $table->string('private_ip', 15)->nullable();
            $table->text('ssh_public_key')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE sim_virtual_machines ADD CONSTRAINT sim_vm_state_chk CHECK (state IN ('Starting','Running','Stopping','Stopped','Destroyed','Error'))");
        Schema::create('sim_async_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('operation', 20);
            $table->string('status', 10);
            $table->foreignUuid('virtual_machine_id')->nullable()->constrained('sim_virtual_machines');
            $table->string('error', 500)->nullable();
            $table->boolean('will_fail')->default(false);
            $table->timestampTz('completes_at');
            $table->timestampsTz();
            $table->index(['status', 'completes_at']);
        });
        DB::statement("ALTER TABLE sim_async_jobs ADD CONSTRAINT sim_job_status_chk CHECK (status IN ('pending','succeeded','failed'))");
    }

    public function down(): void
    {
        foreach (['sim_async_jobs', 'sim_virtual_machines', 'sim_compute_offerings', 'sim_templates', 'sim_zones'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
