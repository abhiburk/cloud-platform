<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Customers' own templates and ISOs (docs/IMAGES.md): images owned by an organization (never in the public catalog),
 * registered from a URL or uploaded, in one region (product_offerings, type image), with their cloud status and size.
 * Their storage is billed per GB-hour when staff price the "Template and ISO storage" option (kind image_storage).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->foreignUuid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('project_id')->nullable()->constrained('projects')->restrictOnDelete();
            $table->string('kind', 8)->default('template');      // template | iso
            $table->string('status', 12)->nullable();            // private: registering | ready | failed | deleted
            $table->string('description', 255)->nullable();
            $table->string('source', 8)->nullable();             // url | upload
            $table->string('format', 10)->nullable();
            $table->string('hypervisor', 30)->nullable();
            $table->string('provider_os_type_id', 100)->nullable();
            $table->unsignedInteger('size_gb')->nullable();
            $table->string('provider_account', 100)->nullable();
            $table->string('provider_project', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->jsonb('price_reference')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['organization_id', 'status']);
        });
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time','cloud_unit','backup_plan','image_storage'))");
        DB::table('catalog_extras')->insert(['id' => (string) Str::uuid7(), 'code' => 'image_storage', 'kind' => 'image_storage', 'quantity_basis' => 'gb',
            'name' => 'Template and ISO storage', 'description' => 'Customers\' own templates and ISOs, kept until deleted.', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('code', 'image_storage')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time','cloud_unit','backup_plan'))");
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'status']);
            foreach (['organization_id', 'project_id', 'created_by'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn(['kind', 'status', 'description', 'source', 'format', 'hypervisor', 'provider_os_type_id', 'size_gb', 'provider_account', 'provider_project',
                'failure_message', 'price_reference', 'ready_at', 'billed_at', 'removed_at', 'billing_ended_at']);
        });
    }
};
