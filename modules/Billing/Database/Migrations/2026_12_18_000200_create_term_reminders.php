<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Renewal reminders already sent: one per term (CloudBill item) and period, so a daily check never repeats one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('term_reminders', function (Blueprint $table): void {
            $table->string('subscription_item_id', 64);
            $table->timestampTz('period_end');
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->timestampTz('sent_at');
            $table->primary(['subscription_item_id', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('term_reminders');
    }
};
