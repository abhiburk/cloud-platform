<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An add-on on a machine (docs/ADDONS.md): its own resource in CloudBill (`service.addon`), billed from when it is
 * delivered and the machine runs, until it is removed or the machine is destroyed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_addons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $table->foreignUuid('extra_id')->constrained('catalog_extras')->restrictOnDelete();
            $table->string('name', 100);
            // pending: staff set it up first; active: delivered; removed / cancelled (removed before it was delivered).
            $table->string('status', 20);
            $table->jsonb('price_reference');
            $table->jsonb('pending_change')->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('delivered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['machine_id', 'status']);
        });
        DB::statement("ALTER TABLE machine_addons ADD CONSTRAINT machine_addons_status_chk CHECK (status IN ('pending','active','removed','cancelled'))");
        // One of each add-on per machine at a time.
        DB::statement("CREATE UNIQUE INDEX machine_addons_one_live ON machine_addons (machine_id, extra_id) WHERE status IN ('pending','active')");
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_addons');
    }
};
