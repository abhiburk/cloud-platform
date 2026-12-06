<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a group's first member was billed and when its last ended: its line on the Subscriptions page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoscale_groups', function (Blueprint $t): void {
            $t->timestampTz('billed_at')->nullable();
            $t->timestampTz('billing_ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('autoscale_groups', fn (Blueprint $t) => $t->dropColumn(['billed_at', 'billing_ended_at']));
    }
};
