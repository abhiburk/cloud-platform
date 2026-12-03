<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An order for a one-time service (docs/ADDONS.md §3): staff do the work, then mark it done, which charges it once in
 * CloudBill (a one-time charge on the organization's subscription, ADR-0061 there). Never charged if cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('extra_id')->constrained('catalog_extras')->restrictOnDelete();
            $table->string('name', 100);
            $table->integer('quantity');
            // What the customer needs (what to migrate, when to call).
            $table->string('details', 2000)->nullable();
            // requested → done (charged) or cancelled (never charged).
            $table->string('status', 20);
            $table->jsonb('price_reference');
            $table->string('note', 1000)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('done_by', 120)->nullable();
            $table->timestampTz('done_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('charged_at')->nullable();
            $table->string('cloudbill_charge_id', 64)->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE service_orders ADD CONSTRAINT service_orders_status_chk CHECK (status IN ('requested','done','cancelled'))");
        DB::statement('ALTER TABLE service_orders ADD CONSTRAINT service_orders_quantity_chk CHECK (quantity BETWEEN 1 AND 1000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('service_orders');
    }
};
