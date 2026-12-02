<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CloudBill's enforcement requests (restrict, suspend, resume, …) as the portal carries them out
 * (docs/CUSTOMER_PLAN.md, "Enforcement"), and the state they leave on the organization's billing profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enforcement_directives', function (Blueprint $t): void {
            $t->uuid('id')->primary();     // CloudBill's directive id
            $t->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('action', 30);
            $t->string('reason', 60)->nullable();
            // received → acting → in_progress → completed | failed | rejected | awaiting_staff (terminate)
            $t->string('status', 20);
            $t->text('message')->nullable();
            $t->timestampTz('received_at');
            $t->timestampTz('acted_at')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->index(['status', 'updated_at']);
        });
        Schema::table('billing_profiles', function (Blueprint $t): void {
            $t->timestampTz('restricted_at')->nullable();
            $t->timestampTz('suspended_at')->nullable();
            $t->timestampTz('terminate_requested_at')->nullable();
            $t->string('enforcement_reason', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_profiles', fn (Blueprint $t) => $t->dropColumn(['restricted_at', 'suspended_at', 'terminate_requested_at', 'enforcement_reason']));
        Schema::dropIfExists('enforcement_directives');
    }
};
