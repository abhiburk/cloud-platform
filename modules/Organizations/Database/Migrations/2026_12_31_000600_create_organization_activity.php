<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What people did in an organization (who created, changed or deleted what), kept for a year. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_activity', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_type', 10);                 // user, token, staff
            $table->string('actor_name', 200);
            $table->string('action', 10);                     // created, changed, deleted
            $table->string('subject_type', 40);               // machine, volume, member…
            $table->string('subject_id', 64);
            $table->string('subject_label', 200);
            $table->jsonb('changes')->default('{}');          // attribute => [old, new] (never secrets)
            $table->string('ip', 45)->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'subject_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_activity');
    }
};
