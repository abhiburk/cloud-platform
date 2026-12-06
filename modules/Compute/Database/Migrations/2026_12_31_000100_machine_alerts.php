<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Alerts on a machine's metrics (docs/MACHINE_ALERTS.md): rules, and each time one fired (an incident). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_alert_rules', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $t->string('metric', 20);                       // cpu, memory, disk, network_out
            $t->decimal('threshold', 10, 2);                // above this (%, or Mbps for network_out)
            $t->unsignedSmallInteger('duration_minutes');   // for this long (5–60)
            $t->boolean('is_enabled')->default(true);
            $t->string('state', 10)->default('ok');         // ok | firing
            $t->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampsTz();
            $t->index(['machine_id', 'is_enabled']);
        });
        Schema::create('machine_alert_incidents', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('rule_id')->constrained('machine_alert_rules')->cascadeOnDelete();
            $t->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $t->timestampTz('started_at');
            $t->timestampTz('resolved_at')->nullable();
            $t->decimal('peak', 12, 2);                     // the highest reading while it fired
            $t->string('resolution', 20)->nullable();       // recovered | machine_stopped | rule_changed
            $t->index(['machine_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_alert_incidents');
        Schema::dropIfExists('machine_alert_rules');
    }
};
