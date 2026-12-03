<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Application\EmailCatalog;

/**
 * Email templates with default content (docs/ADMIN_PLAN.md §7.6): a row per customer email holding its text, the
 * default until staff reword it, with its name, category and whether it is sent yet, for search and filters.
 * `is_enabled` is no longer used (every email is sent from its template).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', function (Blueprint $table): void {
            $table->string('name', 120)->default('');
            $table->string('category', 40)->default('');
            $table->string('description', 255)->nullable();
            $table->boolean('is_live')->default(true);   // false: ready for a feature not built yet
            $table->index('category');
        });
        EmailCatalog::sync();
    }

    public function down(): void
    {
        Schema::table('email_templates', function (Blueprint $table): void {
            $table->dropIndex(['category']);
            $table->dropColumn(['name', 'category', 'description', 'is_live']);
        });
    }
};
