<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A custom compute plan (docs/CUSTOM_COMPUTE.md): customers choose vCPU and memory within its limits; billed per vCPU and
 * per GB of memory. Its cpu / memory_mb hold the smallest machine (its minimums).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->boolean('is_custom')->default(false);
            $table->unsignedSmallInteger('min_cpu')->nullable();
            $table->unsignedSmallInteger('max_cpu')->nullable();
            $table->unsignedSmallInteger('min_memory_gb')->nullable();
            $table->unsignedSmallInteger('max_memory_gb')->nullable();
            $table->unsignedSmallInteger('min_memory_per_cpu_gb')->nullable();
            $table->unsignedSmallInteger('max_memory_per_cpu_gb')->nullable();
        });
        DB::statement('ALTER TABLE catalog_sizes ADD CONSTRAINT catalog_sizes_custom_limits CHECK (NOT is_custom OR (min_cpu >= 1 AND max_cpu >= min_cpu
            AND min_memory_gb >= 1 AND max_memory_gb >= min_memory_gb AND min_memory_per_cpu_gb >= 1 AND max_memory_per_cpu_gb >= min_memory_per_cpu_gb AND disk_gb = 0))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE catalog_sizes DROP CONSTRAINT IF EXISTS catalog_sizes_custom_limits');
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->dropColumn(['is_custom', 'min_cpu', 'max_cpu', 'min_memory_gb', 'max_memory_gb', 'min_memory_per_cpu_gb', 'max_memory_per_cpu_gb']);
        });
    }
};
