<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One reading of a running machine every few minutes (kept 30 days): CPU and memory as read, disk and network as rates
 * worked out from the provider's counters (null on the first reading after a start or reboot), the counters themselves
 * for the next reading, and the boot disk's used space.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_metrics', function (Blueprint $table): void {
            $table->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $table->timestampTz('sampled_at');
            $table->decimal('cpu_percent', 5, 2);
            $table->unsignedInteger('memory_used_mb');
            $table->unsignedInteger('memory_total_mb');
            $table->decimal('disk_read_kbps', 14, 2)->nullable();
            $table->decimal('disk_write_kbps', 14, 2)->nullable();
            $table->decimal('net_in_kbps', 14, 2)->nullable();
            $table->decimal('net_out_kbps', 14, 2)->nullable();
            $table->decimal('boot_disk_used_gb', 10, 2)->nullable();
            $table->unsignedBigInteger('disk_read_kb');
            $table->unsignedBigInteger('disk_write_kb');
            $table->unsignedBigInteger('net_in_kb');
            $table->unsignedBigInteger('net_out_kb');
            $table->primary(['machine_id', 'sampled_at']);
            $table->index('sampled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_metrics');
    }
};
