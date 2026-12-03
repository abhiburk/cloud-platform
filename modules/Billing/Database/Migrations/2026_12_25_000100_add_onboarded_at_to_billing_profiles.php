<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When billing setup was first finished (CloudBill first said "ready"). Set once and never cleared: an empty wallet later
 * makes the account not ready again, but that is "add funds", not setup again (docs/ONBOARDING_JOURNEY.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_profiles', function (Blueprint $table): void {
            $table->timestampTz('onboarded_at')->nullable();
        });
        // Existing profiles: ready now, or once ready (a machine exists only after the account was ready).
        DB::statement('UPDATE billing_profiles SET onboarded_at = COALESCE(readiness_changed_at, now())
            WHERE ready_for_service OR EXISTS (SELECT 1 FROM machines WHERE machines.organization_id = billing_profiles.organization_id)');
    }

    public function down(): void
    {
        Schema::table('billing_profiles', function (Blueprint $table): void {
            $table->dropColumn('onboarded_at');
        });
    }
};
