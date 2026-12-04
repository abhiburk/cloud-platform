<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the platform published to CloudBill (CloudBill ADR-0064; docs/CATALOG_PUBLISHING.md): one offering per product,
 * with what was sent (its fingerprint, so an unchanged product isn't sent again) and whether it went through.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_publications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('product_type', 20);
            $table->uuid('product_id');
            $table->string('offering_code', 100)->unique();
            $table->string('fingerprint', 64)->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
            $table->index(['product_type', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_publications');
    }
};
