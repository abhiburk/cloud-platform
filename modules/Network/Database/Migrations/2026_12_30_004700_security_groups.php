<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security groups (as CloudStack's, in zones with security groups): a project's firewall for machines on
 * security-group networks, made of ingress and egress rules; a machine is in one or more of them. Simulated too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->string('status', 12);   // ready | deleted
            $table->string('provider_group_id', 100);
            $table->string('provider_account', 100)->nullable();
            $table->string('provider_project', 100)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('security_group_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('security_group_id')->constrained('security_groups')->cascadeOnDelete();
            $table->string('direction', 8);   // ingress | egress
            $table->string('protocol', 8);    // tcp | udp | icmp | all
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->string('cidr', 43);
            $table->string('status', 12);     // adding | active | deleting | deleted | failed
            $table->string('provider_rule_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
        });
        Schema::create('machine_security_groups', function (Blueprint $table): void {
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('security_group_id')->constrained('security_groups')->cascadeOnDelete();
            $table->primary(['machine_id', 'security_group_id']);
        });
        Schema::create('sim_security_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 60);
            $table->string('account', 100)->nullable();
            $table->uuid('project_id')->nullable();
            $table->timestampsTz();
        });
        Schema::create('sim_security_group_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('security_group_id');
            $table->string('direction', 8);
            $table->string('protocol', 8);
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->string('cidr', 43);
            $table->timestampsTz();
        });
        Schema::create('sim_vm_security_groups', function (Blueprint $table): void {
            $table->uuid('virtual_machine_id');
            $table->uuid('security_group_id');
            $table->primary(['virtual_machine_id', 'security_group_id']);
        });
    }

    public function down(): void
    {
        foreach (['sim_vm_security_groups', 'sim_security_group_rules', 'sim_security_groups', 'machine_security_groups', 'security_group_rules', 'security_groups'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
