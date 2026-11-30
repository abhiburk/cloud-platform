<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Machines (and the SSH keys they boot with). A machine keeps what was bought: its region, image and size, and the
 * CloudBill price references at creation (staff may re-price a size later; running machines keep their offering).
 * Billing state is explicit: `running_since` (first time it ran), `billed_at` (registered with CloudBill) and
 * `billing_ended_at` (terminated in CloudBill), so a sync can finish anything a failed call left open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssh_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('public_key');
            $table->string('fingerprint', 100);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'fingerprint']);
        });

        Schema::create('machines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 63);
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->foreignUuid('image_id')->constrained('catalog_images')->restrictOnDelete();
            $table->foreignUuid('size_id')->constrained('catalog_sizes')->restrictOnDelete();
            $table->foreignUuid('ssh_key_id')->nullable()->constrained('ssh_keys')->nullOnDelete();
            $table->string('ssh_key_name', 60)->nullable();
            $table->boolean('public_ipv4')->default(true);
            $table->jsonb('price_reference');
            $table->jsonb('ip_price_reference')->nullable();
            $table->string('status', 20);
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_vm_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('public_ip', 45)->nullable();
            $table->string('private_ip', 45)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('running_since')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('destroyed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE machines ADD CONSTRAINT machines_status_chk CHECK (status IN ('provisioning','running','starting','stopping','stopped','rebooting','destroying','destroyed','failed'))");
        // Names are unique among an organization's machines that still exist.
        DB::statement("CREATE UNIQUE INDEX machines_live_name ON machines (organization_id, name) WHERE status NOT IN ('destroyed','failed')");

        Schema::create('machine_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20);
            $table->string('outcome', 20);
            $table->string('message', 500)->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index(['machine_id', 'created_at']);
        });

        Schema::create('compute_limits', function (Blueprint $table): void {
            $table->foreignUuid('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('max_machines');
            $table->unsignedInteger('max_vcpus');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compute_limits');
        Schema::dropIfExists('machine_events');
        Schema::dropIfExists('machines');
        Schema::dropIfExists('ssh_keys');
    }
};
