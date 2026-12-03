<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's network offerings have a guest type (Isolated or L2), as CloudStack's. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_network_offerings', function (Blueprint $table): void {
            $table->string('guest_type', 20)->default('Isolated');
        });
    }

    public function down(): void
    {
        Schema::table('sim_network_offerings', function (Blueprint $table): void {
            $table->dropColumn('guest_type');
        });
    }
};
