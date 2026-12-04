<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's machine settings (CloudStack's VM details). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->jsonb('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->dropColumn('details');
        });
    }
};
