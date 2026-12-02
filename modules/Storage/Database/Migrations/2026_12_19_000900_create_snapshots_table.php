<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Volume snapshots (docs/OPEN_ITEMS.md #8b): billed per GB-hour with CloudBill (storage.snapshot) while they exist. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects');
            $table->foreignUuid('volume_id')->constrained('volumes');
            $table->string('name', 60);
            $table->unsignedInteger('size_gb');
            $table->string('status', 20);   // creating, ready, reverting, deleting, deleted, failed
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_snapshot_id')->nullable();
            $table->string('provider_job_id')->nullable();
            $table->jsonb('price_reference');
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['volume_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('snapshots');
    }
};
