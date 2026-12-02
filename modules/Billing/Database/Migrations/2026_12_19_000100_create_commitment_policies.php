<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Yearly, paid monthly" (docs/BILLING_COMPLETION.md BC6b): the rules staff set for it (one row), and which resources
 * are on it. The rules become CloudBill commitment definitions (ADR-0059 there); a resource keeps the rules it was
 * committed under.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commitment_policies', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('downgrade', 16)->default('keep_commitment');
            $table->string('early_termination', 24)->default('remaining_installments');
            $table->decimal('early_termination_percent', 7, 6)->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE commitment_policies ADD CONSTRAINT commitment_policies_downgrade_chk CHECK (downgrade IN ('keep_commitment','term_end','reduce'))");
        DB::statement("ALTER TABLE commitment_policies ADD CONSTRAINT commitment_policies_early_chk CHECK (early_termination IN ('none','remaining_installments','percent_of_remaining'))");
        DB::statement("ALTER TABLE commitment_policies ADD CONSTRAINT commitment_policies_percent_chk CHECK ((early_termination = 'percent_of_remaining') = (early_termination_percent IS NOT NULL) AND (early_termination_percent IS NULL OR early_termination_percent BETWEEN 0 AND 1))");
        DB::table('commitment_policies')->insert(['enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['machines', 'volumes', 'networks'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->boolean('paid_monthly')->default(false);
            });
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_paid_monthly_chk CHECK (NOT paid_monthly OR billing_cycle = 'annual')");
        }
    }

    public function down(): void
    {
        foreach (['machines', 'volumes', 'networks'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('paid_monthly'));
        }
        Schema::dropIfExists('commitment_policies');
    }
};
