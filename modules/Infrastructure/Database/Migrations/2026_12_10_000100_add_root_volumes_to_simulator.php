<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CloudStack volume types: ROOT (the boot disk, made from the template at deploy) and DATADISK. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_volumes', function (Blueprint $table): void {
            $table->string('type', 10)->default('DATADISK');
        });
    }

    public function down(): void
    {
        Schema::table('sim_volumes', function (Blueprint $table): void {
            $table->dropColumn('type');
        });
    }
};
