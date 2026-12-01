<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Billing cycles (docs/MACHINES.md): a machine is billed hourly (the size's usage price) or for a fixed term, monthly
 * or yearly (the size's fixed-term offering, a recurring price with those cycles). Its public IPv4 and any licence its
 * image carries follow the machine's term. A switch of cycle is recorded as pending until CloudBill has every event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->string('term_offering', 100)->nullable();
        });
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->string('kind', 20)->default('public_ipv4');
        });
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence'))");
        DB::table('catalog_extras')->insert(['id' => (string) Str::uuid7(), 'code' => 'licence_windows_server', 'kind' => 'licence', 'name' => 'Windows Server licence',
            'description' => 'Required for Windows Server images.', 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->foreignUuid('licence_extra_id')->nullable()->constrained('catalog_extras')->nullOnDelete();
        });

        Schema::table('machines', function (Blueprint $table): void {
            $table->string('billing_cycle', 20)->default('hourly');
            $table->jsonb('licence_price_reference')->nullable();
            $table->string('licence_name', 100)->nullable();
            $table->unsignedInteger('billing_version')->default(0);
            $table->jsonb('pending_billing_change')->nullable();
        });
        DB::statement("ALTER TABLE machines ADD CONSTRAINT machines_billing_cycle_chk CHECK (billing_cycle IN ('hourly','monthly','annual'))");
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn(['billing_cycle', 'licence_price_reference', 'licence_name', 'billing_version', 'pending_billing_change']);
        });
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('licence_extra_id');
        });
        DB::table('catalog_extras')->where('code', 'licence_windows_server')->delete();
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->dropColumn('term_offering');
        });
    }
};
