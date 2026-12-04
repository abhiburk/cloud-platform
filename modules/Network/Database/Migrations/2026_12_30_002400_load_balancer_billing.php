<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Load balancers are billed per hour (Cloud services → Load balancers, lb_hour) from active to deleted, when priced. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('load_balancers', function (Blueprint $table): void {
            $table->jsonb('price_reference')->nullable();
            $table->timestampTz('active_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('load_balancers', function (Blueprint $table): void {
            $table->dropColumn(['price_reference', 'active_at', 'removed_at', 'billed_at', 'billing_ended_at']);
        });
    }
};
