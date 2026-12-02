<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Volumes and networks change billing like machines (docs/OPEN_ITEMS.md #1): now, or at the end of their term (a switch
 * stored here and made by their sync); each change numbered so a retry replays in CloudBill.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['volumes', 'networks'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->unsignedInteger('billing_version')->default(0);
                $t->string('billing_switch_to', 20)->nullable();
                $t->boolean('billing_switch_paid_monthly')->default(false);
                $t->timestampTz('billing_switch_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['volumes', 'networks'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['billing_version', 'billing_switch_to', 'billing_switch_paid_monthly', 'billing_switch_at']));
        }
    }
};
