<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email templates (docs/ADMIN_PLAN.md §7.6): staff's own subject and text for a customer email, by the email's key,
 * with {{variables}}; used instead of the built-in text while enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->string('subject', 200);
            $table->text('body');
            $table->boolean('is_enabled')->default(false);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_templates');
    }
};
