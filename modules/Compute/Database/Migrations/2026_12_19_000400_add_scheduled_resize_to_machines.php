<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A resize scheduled for the end of a year paid monthly (docs/OPEN_ITEMS.md #2): made just before the year ends by
 * `platform:machines:scheduled-resizes` — stopped, resized, started again if it was running.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('scheduled_size_id')->nullable()->constrained('catalog_sizes')->nullOnDelete();
            $table->timestampTz('scheduled_resize_at')->nullable();
            $table->boolean('scheduled_restart')->default(false);
            $table->foreignUuid('scheduled_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('scheduled_size_id');
            $table->dropConstrainedForeignId('scheduled_by');
            $table->dropColumn(['scheduled_resize_at', 'scheduled_restart']);
        });
    }
};
