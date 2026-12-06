<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator's autoscale groups (development and tests only); their members are simulated machines. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_autoscale_groups', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('account')->nullable();
            $t->string('project_id')->nullable();
            $t->string('name');
            $t->string('state', 20);
            $t->unsignedSmallInteger('min_members');
            $t->unsignedSmallInteger('max_members');
            $t->string('lb_rule_id');
            $t->string('zone_id');
            $t->string('network_id');
            $t->string('template_id');
            $t->string('compute_offering_id');
            $t->json('scale_up');
            $t->json('scale_down');
            $t->timestampsTz();
        });
        Schema::table('sim_virtual_machines', fn (Blueprint $t) => $t->uuid('autoscale_group_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $t) => $t->dropColumn('autoscale_group_id'));
        Schema::dropIfExists('sim_autoscale_groups');
    }
};
