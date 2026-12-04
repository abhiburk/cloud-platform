<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal projects mapped to the cloud's own projects, for connections set to "one cloud project per portal project"
 * (docs/NETWORKING.md, projects). Resources record the cloud project they were made in (null: the account itself).
 * The simulator keeps projects too.
 */
return new class extends Migration
{
    private const array RESOURCES = ['networks', 'vpcs', 'machines', 'volumes'];

    private const array SIMULATED = ['sim_virtual_machines', 'sim_volumes', 'sim_networks', 'sim_vpcs', 'sim_public_ips'];

    public function up(): void
    {
        Schema::create('cloud_projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->constrained('connections')->cascadeOnDelete();
            $table->string('provider_project_id', 100);
            $table->timestampsTz();
            $table->unique(['project_id', 'connection_id']);
        });
        foreach (self::RESOURCES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('provider_project', 100)->nullable();
            });
        }
        Schema::create('sim_projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('account', 100);
            $table->timestampsTz();
        });
        foreach (self::SIMULATED as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('project_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::SIMULATED as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('project_id');
            });
        }
        Schema::dropIfExists('sim_projects');
        foreach (self::RESOURCES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('provider_project');
            });
        }
        Schema::dropIfExists('cloud_projects');
    }
};
