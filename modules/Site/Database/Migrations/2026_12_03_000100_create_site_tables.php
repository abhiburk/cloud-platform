<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Branding (the operator's words, logo and contact details: separate from the theme, which is the look) and legal
 * documents (versioned terms, privacy policy…, with who accepted which version). One default brand today; more come
 * with white-labelling.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->boolean('is_default')->default(false);
            $table->string('name', 80);
            $table->string('theme', 30)->default('workspace');
            $table->string('logo_path')->nullable();
            $table->string('favicon_path')->nullable();
            $table->string('headline', 160);
            $table->string('pitch', 400)->nullable();
            $table->jsonb('highlights')->default('[]');
            $table->string('footer_line', 160)->nullable();
            $table->string('support_email', 320)->nullable();
            $table->string('support_phone', 30)->nullable();
            $table->string('company_legal_name', 200)->nullable();
            $table->string('company_address', 400)->nullable();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX brands_one_default ON brands (is_default) WHERE is_default');

        Schema::create('legal_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 30);
            $table->string('title', 120);
            $table->string('version', 30);
            $table->text('content')->nullable();
            $table->string('external_url', 1000)->nullable();
            $table->timestampTz('effective_at');
            $table->timestampTz('published_at')->nullable();
            $table->boolean('requires_acceptance')->default(false);
            $table->timestampsTz();
            $table->unique(['kind', 'version']);
            $table->index(['kind', 'published_at']);
        });
        DB::statement("ALTER TABLE legal_documents ADD CONSTRAINT legal_documents_kind_chk CHECK (kind IN ('terms','privacy','acceptable_use','refund','data_processing'))");
        DB::statement('ALTER TABLE legal_documents ADD CONSTRAINT legal_documents_body_chk CHECK ((content IS NULL) <> (external_url IS NULL))');

        Schema::create('legal_acceptances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('legal_document_id')->constrained()->restrictOnDelete();
            $table->timestampTz('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->unique(['user_id', 'legal_document_id']);
        });

        // Today's portal text becomes the default brand, so nothing changes until someone edits it.
        DB::table('brands')->insert([
            'id' => (string) Str::uuid7(), 'is_default' => true, 'name' => 'Jeev Cloud', 'theme' => 'workspace',
            'headline' => 'Servers in Mumbai and Pune, billed by the hour.',
            'pitch' => 'Launch a machine in under a minute. Pay from a prepaid wallet or later by invoice, with GST invoices every month.',
            'highlights' => json_encode(['GST-ready invoices', 'Indian data centres']),
            'footer_line' => 'GST-ready invoices · Indian data centres',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_acceptances');
        Schema::dropIfExists('legal_documents');
        Schema::dropIfExists('brands');
    }
};
