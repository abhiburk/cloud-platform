<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing configuration lives in CloudBill: "yearly, paid monthly" is offered where CloudBill has an active commitment
 * definition for the yearly offering, with that definition's rules. The portal keeps no rules of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('commitment_policies');
    }

    public function down(): void
    {
        Schema::create('commitment_policies', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('downgrade', 16)->default('keep_commitment');
            $table->string('early_termination', 24)->default('remaining_installments');
            $table->decimal('early_termination_percent', 7, 6)->nullable();
            $table->timestampsTz();
        });
    }
};
