<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Load balancers on extra public IPs (docs/NETWORKING.md, N3): one public port shared by machines of the IP's network
 * (round robin, least connections or by source address). Free: the IP is what is billed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('load_balancers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('public_ip_id')->constrained('public_ips')->cascadeOnDelete();
            $table->string('name', 63);
            $table->string('algorithm', 10);
            $table->string('protocol', 3);
            $table->unsignedInteger('public_port');
            $table->unsignedInteger('private_port');
            $table->string('status', 20);   // adding | active | deleting | deleted | failed
            $table->string('provider_lb_id', 100)->nullable()->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['public_ip_id', 'status']);
        });
        DB::statement("ALTER TABLE load_balancers ADD CONSTRAINT lb_status_chk CHECK (status IN ('adding','active','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE load_balancers ADD CONSTRAINT lb_algorithm_chk CHECK (algorithm IN ('roundrobin','leastconn','source'))");
        DB::statement("ALTER TABLE load_balancers ADD CONSTRAINT lb_protocol_chk CHECK (protocol IN ('tcp','udp'))");
        DB::statement('ALTER TABLE load_balancers ADD CONSTRAINT lb_ports_chk CHECK (public_port BETWEEN 1 AND 65535 AND private_port BETWEEN 1 AND 65535)');

        Schema::create('load_balancer_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('load_balancer_id')->constrained('load_balancers')->cascadeOnDelete();
            $table->foreignUuid('machine_id')->constrained('machines')->cascadeOnDelete();
            $table->string('status', 20);   // waiting (the balancer is being added) | adding | active | removing | removed | failed
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE load_balancer_members ADD CONSTRAINT lbm_status_chk CHECK (status IN ('waiting','adding','active','removing','removed','failed'))");
        DB::statement("CREATE UNIQUE INDEX lbm_live ON load_balancer_members (load_balancer_id, machine_id) WHERE status NOT IN ('removed','failed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('load_balancer_members');
        Schema::dropIfExists('load_balancers');
    }
};
