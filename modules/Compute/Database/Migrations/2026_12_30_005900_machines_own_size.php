<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A machine's own vCPU and memory (docs/CUSTOM_COMPUTE.md): a fixed plan's values, or what the customer chose on a custom
 * plan. Existing machines take their plan's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->unsignedSmallInteger('cpu')->nullable();
            $table->unsignedInteger('memory_mb')->nullable();
        });
        DB::statement('UPDATE machines SET cpu = s.cpu, memory_mb = s.memory_mb FROM catalog_sizes s WHERE s.id = machines.size_id');
        DB::statement('ALTER TABLE machines ALTER COLUMN cpu SET NOT NULL, ALTER COLUMN memory_mb SET NOT NULL');
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn(['cpu', 'memory_mb']);
        });
    }
};
