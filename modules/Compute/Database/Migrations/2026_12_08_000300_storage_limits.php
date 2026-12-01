<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-organization limit for volumes (total GB), next to machines and vCPUs. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compute_limits', function (Blueprint $table): void {
            $table->unsignedInteger('max_volume_gb')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compute_limits', function (Blueprint $table): void {
            $table->dropColumn('max_volume_gb');
        });
    }
};
