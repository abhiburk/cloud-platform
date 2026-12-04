<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Network ACLs for VPC tiers (docs/NETWORKING.md, VPCs): a tier starts with the VPC's default_allow list; its first
 * rule gives it its own list (created in the cloud, an "allow all outbound" rule added, then the tier switched to it),
 * after which only what the rules allow gets in or out. Rules apply in number order. Free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('networks', function (Blueprint $table): void {
            $table->string('provider_acl_list_id', 100)->nullable();
            $table->string('acl_state', 20)->nullable();   // null: default_allow | creating | replacing | custom
            $table->string('acl_job_id', 100)->nullable();
        });
        Schema::create('network_acl_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('network_id')->constrained('networks')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('protocol', 4);
            $table->unsignedInteger('start_port')->nullable();
            $table->unsignedInteger('end_port')->nullable();
            $table->jsonb('cidrs');
            $table->string('action', 5);
            $table->string('direction', 7);
            $table->string('status', 20);   // waiting (for the tier's list) | adding | active | deleting | deleted | failed
            $table->string('provider_rule_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE network_acl_rules ADD CONSTRAINT acl_status_chk CHECK (status IN ('waiting','adding','active','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE network_acl_rules ADD CONSTRAINT acl_protocol_chk CHECK (protocol IN ('tcp','udp','icmp','all'))");
        DB::statement("ALTER TABLE network_acl_rules ADD CONSTRAINT acl_action_chk CHECK (action IN ('allow','deny'))");
        DB::statement("ALTER TABLE network_acl_rules ADD CONSTRAINT acl_direction_chk CHECK (direction IN ('ingress','egress'))");
        DB::statement("ALTER TABLE network_acl_rules ADD CONSTRAINT acl_ports_chk CHECK ((protocol IN ('icmp','all') AND start_port IS NULL AND end_port IS NULL) OR (protocol IN ('tcp','udp') AND start_port BETWEEN 1 AND 65535 AND end_port BETWEEN start_port AND 65535))");
        DB::statement("CREATE UNIQUE INDEX acl_live_number ON network_acl_rules (network_id, number) WHERE status NOT IN ('deleted','failed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('network_acl_rules');
        Schema::table('networks', function (Blueprint $table): void {
            $table->dropColumn(['provider_acl_list_id', 'acl_state', 'acl_job_id']);
        });
    }
};
