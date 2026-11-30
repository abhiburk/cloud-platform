<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing onboarding (docs/ONBOARDING_JOURNEY.md): each organization's link to its CloudBill customer and billing
 * account with the last readiness CloudBill reported; identity checks (results only, never identity numbers); and
 * CloudBill webhook events, stored once per event id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->unique()->constrained()->cascadeOnDelete();
            // Seed of the billing setup's idempotency keys: identical retries share a key, corrected details get a new one.
            $table->uuid('setup_idempotency_key');
            $table->string('customer_type', 12)->nullable();
            $table->string('payment_model', 10)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('country_code', 2)->nullable();
            $table->string('cloudbill_customer_id', 64)->nullable()->unique();
            $table->string('cloudbill_billing_account_id', 64)->nullable()->unique();
            $table->boolean('ready_for_service')->default(false);
            $table->string('readiness_reason', 40)->nullable();
            $table->unsignedBigInteger('readiness_version')->default(0);
            $table->timestampTz('readiness_changed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE billing_profiles ADD CONSTRAINT billing_profiles_choices_chk CHECK ((customer_type IS NULL OR customer_type IN ('business','individual')) AND (payment_model IS NULL OR payment_model IN ('prepaid','postpaid')))");

        Schema::create('kyc_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider', 30);
            $table->string('method', 30);
            $table->string('status', 12);
            $table->string('provider_reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'created_at']);
        });
        DB::statement("ALTER TABLE kyc_checks ADD CONSTRAINT kyc_checks_status_chk CHECK (status IN ('pending','verified','rejected'))");

        Schema::create('cloudbill_events', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('type', 80);
            $table->jsonb('payload');
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloudbill_events');
        Schema::dropIfExists('kyc_checks');
        Schema::dropIfExists('billing_profiles');
    }
};
