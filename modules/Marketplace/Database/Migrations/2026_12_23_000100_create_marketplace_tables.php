<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace apps (docs/MARKETPLACE.md): staff-made ready machines, an image plus a startup script run on first boot.
 * We manage nothing after the install. Every script save is a version (kept, never changed); each machine records
 * the app and the version it got.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_apps', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('slug', 60)->unique();
            $t->string('name', 80);
            $t->string('summary', 160);
            $t->text('description')->nullable();
            $t->string('category', 40);
            $t->string('logo_path')->nullable();
            $t->unsignedSmallInteger('min_vcpus')->nullable();
            $t->unsignedInteger('min_memory_mb')->nullable();
            $t->unsignedInteger('min_disk_gb')->nullable();
            $t->boolean('needs_public_ip')->default(false);
            $t->jsonb('ports')->default('[]');                 // [{port, protocol, purpose}]
            $t->unsignedSmallInteger('install_minutes')->nullable();
            $t->text('after_install')->nullable();             // notes shown on the machine; {{public_ip}}, {{username}}, {{machine_name}}
            $t->boolean('is_enabled')->default(false);
            $t->integer('sort')->default(0);
            $t->timestampsTz();
        });
        Schema::create('marketplace_app_images', function (Blueprint $t): void {
            $t->foreignUuid('marketplace_app_id')->constrained()->cascadeOnDelete();
            $t->string('image_name', 100);                     // a catalogue image by name (one per region)
            $t->primary(['marketplace_app_id', 'image_name']);
        });
        Schema::create('marketplace_app_versions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('marketplace_app_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->text('script');
            $t->char('script_sha256', 64);
            $t->string('created_by', 120)->nullable();
            $t->timestampTz('created_at');
            $t->unique(['marketplace_app_id', 'version']);
        });
        Schema::table('machines', function (Blueprint $t): void {
            $t->foreignUuid('marketplace_app_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('marketplace_app_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('marketplace_app_id');
            $t->dropColumn('marketplace_app_version');
        });
        Schema::dropIfExists('marketplace_app_versions');
        Schema::dropIfExists('marketplace_app_images');
        Schema::dropIfExists('marketplace_apps');
    }
};
