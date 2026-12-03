<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extra public IPs acquired on a network by hand (docs/NETWORKING.md, N3), billed per IP from acquire to release
 * (network.ip_address at the public IPv4 price, hourly); a machine's own IP keeps price_reference null (billed with
 * the machine). Port forwarding: public ports of an extra IP → the same number of ports on a machine of its network.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->jsonb('price_reference')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
        });
        Schema::create('port_forwarding_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('public_ip_id')->constrained('public_ips')->cascadeOnDelete();
            $table->foreignUuid('machine_id')->constrained('machines')->restrictOnDelete();
            $table->string('protocol', 3);
            $table->unsignedInteger('public_start');
            $table->unsignedInteger('public_end');
            $table->unsignedInteger('private_start');
            $table->unsignedInteger('private_end');
            $table->string('status', 20);   // adding | active | deleting | deleted | failed
            $table->string('provider_rule_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['public_ip_id', 'status']);
        });
        DB::statement("ALTER TABLE port_forwarding_rules ADD CONSTRAINT pf_status_chk CHECK (status IN ('adding','active','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE port_forwarding_rules ADD CONSTRAINT pf_protocol_chk CHECK (protocol IN ('tcp','udp'))");
        DB::statement('ALTER TABLE port_forwarding_rules ADD CONSTRAINT pf_ports_chk CHECK (public_start BETWEEN 1 AND 65535 AND public_end BETWEEN public_start AND 65535
            AND private_start BETWEEN 1 AND 65535 AND private_end - private_start = public_end - public_start AND private_end <= 65535)');
    }

    public function down(): void
    {
        Schema::dropIfExists('port_forwarding_rules');
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['price_reference', 'billed_at', 'released_at', 'billing_ended_at']);
        });
    }
};
