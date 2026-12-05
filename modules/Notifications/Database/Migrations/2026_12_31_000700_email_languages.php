<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emails in more languages (docs/PORTAL_IMPROVEMENTS.md §3): each person's language, and staff's translation of an
 * email per language (English, the default, stays in email_templates).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('locale', 10)->nullable();
        });
        Schema::create('email_template_translations', function (Blueprint $table): void {
            $table->string('key', 80);
            $table->string('locale', 10);
            $table->string('subject', 200);
            $table->text('body');
            $table->timestampTz('updated_at');
            $table->primary(['key', 'locale']);
            $table->foreign('key')->references('key')->on('email_templates')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_template_translations');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('locale');
        });
    }
};
