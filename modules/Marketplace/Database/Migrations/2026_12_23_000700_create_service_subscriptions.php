<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An organization's account service (docs/ADDONS.md §2): its own resource in CloudBill (`service.account`) on the
 * organization's subscription, billed monthly or yearly from when it works until it is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('extra_id')->constrained('catalog_extras')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('service_group', 40)->nullable();
            // pending: staff set it up first; active; ended (cancelled after it worked) / cancelled (before).
            $table->string('status', 20);
            $table->string('billing_cycle', 20);
            $table->jsonb('price_reference');
            $table->string('note', 1000)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delivered_by', 120)->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE service_subscriptions ADD CONSTRAINT service_subscriptions_status_chk CHECK (status IN ('pending','active','ended','cancelled'))");
        DB::statement("ALTER TABLE service_subscriptions ADD CONSTRAINT service_subscriptions_cycle_chk CHECK (billing_cycle IN ('monthly','annual'))");
        // One of each service, and one per group, live at a time.
        DB::statement("CREATE UNIQUE INDEX service_subscriptions_one_live ON service_subscriptions (organization_id, extra_id) WHERE status IN ('pending','active')");
        DB::statement("CREATE UNIQUE INDEX service_subscriptions_one_per_group ON service_subscriptions (organization_id, service_group) WHERE status IN ('pending','active') AND service_group IS NOT NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('service_subscriptions');
    }
};
