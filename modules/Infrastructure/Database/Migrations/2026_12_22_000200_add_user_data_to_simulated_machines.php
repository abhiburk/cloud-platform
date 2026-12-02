<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator keeps the startup script (user data) a machine was deployed with, as CloudStack does. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $t) => $t->text('user_data')->nullable());
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $t) => $t->dropColumn('user_data'));
    }
};
