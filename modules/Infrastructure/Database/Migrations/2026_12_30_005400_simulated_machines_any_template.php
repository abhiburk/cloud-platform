<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A simulated machine's template can be a customer's own template or ISO (sim_images), not only a built-in one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $table) => $table->dropForeign(['template_id']));
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $table) => $table->foreign('template_id')->references('id')->on('sim_templates'));
    }
};
