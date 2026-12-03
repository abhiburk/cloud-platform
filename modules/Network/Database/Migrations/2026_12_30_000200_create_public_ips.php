<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public IPs and their firewall rules (docs/NETWORKING.md, N2): a machine's public IPv4 is an IP acquired on its
 * network and pointed at it by static NAT, with the sign-in port open. Billed with the machine (its IPv4 price), so
 * these records carry no price. Inbound traffic is refused unless a firewall rule allows it (CloudStack).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_ips', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('network_id')->constrained('networks')->restrictOnDelete();
            $table->foreignUuid('machine_id')->nullable()->constrained('machines')->nullOnDelete();
            $table->string('address', 45)->nullable();
            $table->string('provider_ip_id', 100)->nullable()->unique();
            $table->string('status', 20);   // acquiring | ready | releasing | released | failed
            $table->string('pending_operation', 20)->nullable();   // acquire | release
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE public_ips ADD CONSTRAINT public_ips_status_chk CHECK (status IN ('acquiring','ready','releasing','released','failed'))");

        Schema::create('firewall_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('public_ip_id')->constrained('public_ips')->cascadeOnDelete();
            $table->string('protocol', 4);
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->jsonb('cidrs');
            $table->string('status', 20);   // adding | active | deleting | deleted | failed
            $table->string('provider_rule_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['public_ip_id', 'status']);
        });
        DB::statement("ALTER TABLE firewall_rules ADD CONSTRAINT firewall_rules_status_chk CHECK (status IN ('adding','active','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE firewall_rules ADD CONSTRAINT firewall_rules_protocol_chk CHECK (protocol IN ('tcp','udp','icmp'))");
        DB::statement('ALTER TABLE firewall_rules ADD CONSTRAINT firewall_rules_ports_chk CHECK ((protocol = \'icmp\' AND start_port IS NULL AND end_port IS NULL) OR (protocol <> \'icmp\' AND start_port BETWEEN 1 AND 65535 AND end_port BETWEEN start_port AND 65535))');
    }

    public function down(): void
    {
        Schema::dropIfExists('firewall_rules');
        Schema::dropIfExists('public_ips');
    }
};
