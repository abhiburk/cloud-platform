<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff signed into the portal as a customer, for support (docs/ADMIN_PLAN.md): who, as whom, why, when. Never deleted. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_impersonations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('reason', 500);
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->index(['organization_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_impersonations');
    }
};
