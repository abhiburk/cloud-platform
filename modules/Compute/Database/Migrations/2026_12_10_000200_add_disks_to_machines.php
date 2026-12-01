<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Disks priced apart from the size (docs/COMPUTE_AND_DISK_PRICING.md): the boot disk chosen with the machine and its
 * price, and the extra volumes ordered with it (created and attached once it runs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->unsignedInteger('boot_disk_gb')->nullable();
            $table->jsonb('boot_disk_price_reference')->nullable();
            $table->jsonb('extra_volumes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn(['boot_disk_gb', 'boot_disk_price_reference', 'extra_volumes']);
        });
    }
};
