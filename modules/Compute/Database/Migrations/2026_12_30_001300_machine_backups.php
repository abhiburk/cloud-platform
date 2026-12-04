<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Machine backups (docs/ADMIN_PLAN.md S3d/S4.5): a machine follows a backup plan (its backup offering in the region,
 * on the plan's schedule); each backup is billed per GB (CloudBill storage.backup, the plan's price) from when it is
 * taken until it is deleted. Backups the cloud takes on schedule are found by platform:machines:sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('backup_plan_id')->nullable()->constrained('catalog_extras')->restrictOnDelete();
            $table->string('backup_status', 20)->nullable();   // enabling | on | backing_up | disabling
            $table->string('backup_job_id', 100)->nullable();
            $table->jsonb('backup_price_reference')->nullable();   // per GB
            $table->string('backup_failure', 500)->nullable();
            $table->timestampTz('backups_synced_at')->nullable();
        });
        Schema::create('backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('machine_id')->constrained('machines')->restrictOnDelete();
            $table->string('provider_backup_id', 100)->unique();
            $table->unsignedInteger('size_gb');
            $table->string('status', 20);   // ready | restoring | deleting | deleted
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->jsonb('price_reference');
            $table->timestampTz('taken_at');
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['machine_id', 'status']);
        });
        DB::statement("ALTER TABLE backups ADD CONSTRAINT backups_status_chk CHECK (status IN ('ready','restoring','deleting','deleted'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('backup_plan_id');
            $table->dropColumn(['backup_status', 'backup_job_id', 'backup_price_reference', 'backup_failure', 'backups_synced_at']);
        });
    }
};
