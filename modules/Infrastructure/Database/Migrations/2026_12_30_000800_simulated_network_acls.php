<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's network ACL lists in VPCs, their rules, and which list a tier uses (as CloudStack). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_network_acl_lists', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('vpc_id')->constrained('sim_vpcs')->cascadeOnDelete();
            $table->string('name');
            $table->string('state', 10);   // Creating | Ready
            $table->timestampsTz();
        });
        Schema::create('sim_network_acl_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('list_id')->constrained('sim_network_acl_lists')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('protocol', 4);
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->text('cidrs');
            $table->string('action', 5);
            $table->string('direction', 7);
            $table->string('state', 10);   // Add | Active | Revoked
            $table->timestampsTz();
        });
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->uuid('acl_list_id')->nullable();   // null: the VPC's default_allow
        });
    }

    public function down(): void
    {
        Schema::table('sim_networks', function (Blueprint $table): void {
            $table->dropColumn('acl_list_id');
        });
        Schema::dropIfExists('sim_network_acl_rules');
        Schema::dropIfExists('sim_network_acl_lists');
    }
};
