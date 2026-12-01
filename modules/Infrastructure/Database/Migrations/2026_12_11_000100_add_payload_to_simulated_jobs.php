<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a job changes when it finishes (resizeVolume: the new size; scaleVirtualMachine: the new compute offering). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_async_jobs', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_async_jobs', function (Blueprint $table): void {
            $table->dropColumn('payload');
        });
    }
};
