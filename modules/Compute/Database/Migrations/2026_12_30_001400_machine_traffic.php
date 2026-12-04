<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandwidth (docs/ADMIN_PLAN.md S4.5): each machine's traffic per hour from its network counters (KB in and out), and
 * the part billed (outbound after the plan's included GB for the month; inbound when charged). Billed directions are
 * CloudBill resources network.bandwidth ("{machine}:out", "{machine}:in") whose usage events carry the GB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_traffic', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $table->timestampTz('hour');
            $table->unsignedBigInteger('in_kb');
            $table->unsignedBigInteger('out_kb');
            $table->unsignedBigInteger('billable_in_kb')->default(0);
            $table->unsignedBigInteger('billable_out_kb')->default(0);
            $table->timestampTz('reported_at')->nullable();
            $table->timestampsTz();
            $table->unique(['machine_id', 'hour']);
        });
        Schema::table('machines', function (Blueprint $table): void {
            $table->jsonb('bandwidth_billing')->nullable();   // {out|in: {offering, meter, billed_at}, ended_at}
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn('bandwidth_billing');
        });
        Schema::dropIfExists('machine_traffic');
    }
};
