<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's load balancer stickiness policies (one per balancer, as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_lb_stickiness_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('load_balancer_id')->constrained('sim_load_balancers')->cascadeOnDelete();
            $table->string('method', 20);
            $table->string('name');
            $table->jsonb('params')->default('{}');
            $table->string('state', 10);   // Add | Active | Revoked
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_lb_stickiness_policies');
    }
};
