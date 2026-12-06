<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator's groups keep any number of policies (with their conditions) and a polling interval. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_autoscale_groups', function (Blueprint $t): void {
            $t->json('policies')->nullable();
            $t->unsignedInteger('interval_seconds')->default(30);
            $t->json('scale_up')->nullable()->change();
            $t->json('scale_down')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('sim_autoscale_groups', fn (Blueprint $t) => $t->dropColumn(['policies', 'interval_seconds']));
    }
};
