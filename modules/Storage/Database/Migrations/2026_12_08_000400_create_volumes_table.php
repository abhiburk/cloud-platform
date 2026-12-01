<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data volumes (docs/VOLUMES_AND_IPS.md). A volume exists in one region, attaches to at most one machine there, and
 * is billed per GB from the moment it exists until it is deleted, attached or not. Billing state is explicit
 * (ready_at, billed_at, billing_ended_at) so the sync can finish anything a failed CloudBill call left open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('volumes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 63);
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->unsignedInteger('size_gb');
            $table->string('billing_cycle', 20);
            $table->jsonb('price_reference');
            $table->string('status', 20);
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_volume_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->foreignUuid('machine_id')->nullable()->constrained('machines')->restrictOnDelete();
            $table->foreignUuid('attach_to_machine_id')->nullable()->constrained('machines')->restrictOnDelete();
            $table->unsignedSmallInteger('device_id')->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE volumes ADD CONSTRAINT volumes_status_chk CHECK (status IN ('creating','available','attaching','attached','detaching','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE volumes ADD CONSTRAINT volumes_billing_cycle_chk CHECK (billing_cycle IN ('hourly','monthly','annual'))");
        DB::statement("CREATE UNIQUE INDEX volumes_live_name ON volumes (organization_id, name) WHERE status NOT IN ('deleted','failed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('volumes');
    }
};
