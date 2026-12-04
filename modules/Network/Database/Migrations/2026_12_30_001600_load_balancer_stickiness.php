<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A load balancer's sticky sessions: the policy in force ({method, params}), the one wanted next while the old one is
 * removed, its id in the cloud, and the job changing it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('load_balancers', function (Blueprint $table): void {
            $table->jsonb('stickiness')->nullable();
            $table->jsonb('stickiness_wanted')->nullable();
            $table->string('provider_stickiness_id', 100)->nullable();
            $table->string('stickiness_status', 12)->nullable();   // applying | active | removing
            $table->string('stickiness_job_id', 100)->nullable();
            $table->string('stickiness_failure', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('load_balancers', function (Blueprint $table): void {
            $table->dropColumn(['stickiness', 'stickiness_wanted', 'provider_stickiness_id', 'stickiness_status', 'stickiness_job_id', 'stickiness_failure']);
        });
    }
};
