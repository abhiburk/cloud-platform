<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A machine on a custom plan (docs/CUSTOM_COMPUTE.md): its memory's price (billed apart) and the size a resize moves it to. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->jsonb('memory_price_reference')->nullable();
            $table->unsignedSmallInteger('resize_to_cpu')->nullable();
            $table->unsignedInteger('resize_to_memory_mb')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn(['memory_price_reference', 'resize_to_cpu', 'resize_to_memory_mb']);
        });
    }
};
