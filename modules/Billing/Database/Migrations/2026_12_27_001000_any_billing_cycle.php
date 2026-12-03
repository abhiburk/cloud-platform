<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing cycles of any length (docs/ADMIN_PLAN.md): resources take hourly or any of CloudBill's recurring cycles
 * (monthly, annual, every 6 months…), so the columns accept a cycle code; paying monthly applies to any term longer
 * than a month.
 */
return new class extends Migration
{
    private const string CODE = "'^[a-z0-9][a-z0-9._-]{0,99}$'";

    public function up(): void
    {
        foreach (['machines', 'volumes', 'networks'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_billing_cycle_chk");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_billing_cycle_chk CHECK (billing_cycle ~ ".self::CODE.')');
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_paid_monthly_chk");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_paid_monthly_chk CHECK (NOT paid_monthly OR billing_cycle NOT IN ('hourly','monthly'))");
        }
        DB::statement('ALTER TABLE service_subscriptions DROP CONSTRAINT service_subscriptions_cycle_chk');
        DB::statement("ALTER TABLE service_subscriptions ADD CONSTRAINT service_subscriptions_cycle_chk CHECK (billing_cycle <> 'hourly' AND billing_cycle ~ ".self::CODE.')');
    }

    public function down(): void
    {
        foreach (['machines', 'volumes', 'networks'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_billing_cycle_chk");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_billing_cycle_chk CHECK (billing_cycle IN ('hourly','monthly','annual'))");
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_paid_monthly_chk");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_paid_monthly_chk CHECK (NOT paid_monthly OR billing_cycle = 'annual')");
        }
        DB::statement('ALTER TABLE service_subscriptions DROP CONSTRAINT service_subscriptions_cycle_chk');
        DB::statement("ALTER TABLE service_subscriptions ADD CONSTRAINT service_subscriptions_cycle_chk CHECK (billing_cycle IN ('monthly','annual'))");
    }
};
