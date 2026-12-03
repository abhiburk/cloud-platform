<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * VPCs (docs/NETWORKING.md, VPCs): a customer's virtual private cloud of a VPC type, billed from when its router runs
 * (CloudBill resource type network.vpc). Its tiers are networks with a vpc_id, using the region's tier offering; a
 * tier has a price only when the tenant bills tiers (Cloud services → VPC tiers), so a network's price is optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpcs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('name', 63);
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->foreignUuid('type_id')->constrained('catalog_network_offerings')->restrictOnDelete();
            $table->string('cidr', 18);
            $table->string('billing_cycle', 100);
            $table->boolean('paid_monthly')->default(false);
            $table->jsonb('price_reference');
            $table->string('status', 20);   // creating | ready | deleting | deleted | failed
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_vpc_id', 100)->unique();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('source_nat_ip', 45)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('billed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('billing_ended_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE vpcs ADD CONSTRAINT vpcs_status_chk CHECK (status IN ('creating','ready','deleting','deleted','failed'))");
        DB::statement("ALTER TABLE vpcs ADD CONSTRAINT vpcs_paid_monthly_chk CHECK (NOT paid_monthly OR billing_cycle NOT IN ('hourly','monthly'))");
        DB::statement("CREATE UNIQUE INDEX vpcs_live_name ON vpcs (project_id, name) WHERE status NOT IN ('deleted','failed')");

        Schema::table('networks', function (Blueprint $table): void {
            $table->foreignUuid('vpc_id')->nullable()->constrained('vpcs')->restrictOnDelete();
        });
        Schema::table('networks', function (Blueprint $table): void {
            $table->jsonb('price_reference')->nullable()->change();   // a tier billed by nobody
        });

        $now = now();
        foreach (['starter' => 1, 'standard' => 3, 'business' => 10] as $tier => $limit) {
            $id = DB::table('quota_tiers')->where('code', $tier)->value('id');
            if ($id !== null) {
                DB::table('quota_tier_limits')->insertOrIgnore(['id' => (string) Str::uuid7(), 'quota_tier_id' => $id, 'resource' => 'network.vpcs', 'region_id' => null, 'limit' => $limit, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('quota_tier_limits')->where('resource', 'network.vpcs')->delete();
        Schema::table('networks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('vpc_id');
        });
        Schema::dropIfExists('vpcs');
    }
};
