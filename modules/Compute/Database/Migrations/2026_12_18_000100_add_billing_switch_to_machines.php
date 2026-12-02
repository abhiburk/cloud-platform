<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A billing change the customer scheduled for the end of the machine's term (e.g. to hourly), made shortly before it renews. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->string('billing_switch_to', 20)->nullable();
            $table->timestampTz('billing_switch_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('machines', fn (Blueprint $table) => $table->dropColumn(['billing_switch_to', 'billing_switch_at']));
    }
};
