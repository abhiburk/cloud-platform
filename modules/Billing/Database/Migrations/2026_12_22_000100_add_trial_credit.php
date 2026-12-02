<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trial credit (CloudBill ADR-0060): asked for once identity is verified. An identity check keeps only a keyed hash of
 * who was verified (never the document number), so the trial is once per person; the billing profile keeps where its
 * trial stands, when it ends, and whether the "ends soon" reminder went out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_checks', fn (Blueprint $t) => $t->char('identity_hash', 64)->nullable());
        Schema::table('billing_profiles', function (Blueprint $t): void {
            $t->string('trial_credit_status', 16)->nullable();   // granted, refused (used before / not offered), pending (to retry)
            $t->timestampTz('trial_credit_expires_at')->nullable();
            $t->timestampTz('trial_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_profiles', fn (Blueprint $t) => $t->dropColumn(['trial_credit_status', 'trial_credit_expires_at', 'trial_reminded_at']));
        Schema::table('kyc_checks', fn (Blueprint $t) => $t->dropColumn('identity_hash'));
    }
};
