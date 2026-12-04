<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The ISO in a simulated machine's CD drive (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->string('iso_id', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->dropColumn('iso_id');
        });
    }
};
