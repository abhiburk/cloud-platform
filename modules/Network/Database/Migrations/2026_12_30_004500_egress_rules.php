<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An isolated network's egress rules (CloudStack's egress firewall): what its machines may send out. With the network
 * type's default "allow", a rule blocks that traffic; with "deny", a rule allows it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('egress_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('network_id')->constrained('networks')->cascadeOnDelete();
            $table->string('protocol', 8);   // tcp | udp | icmp | all
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->jsonb('cidrs');        // from these addresses of the network
            $table->jsonb('dest_cidrs');   // to these addresses
            $table->string('status', 12);  // adding | active | deleting | deleted | failed
            $table->string('provider_rule_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('egress_rules');
    }
};
