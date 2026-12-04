<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Network ACL lists belong to the VPC (as CloudStack): named lists of rules that tiers use. A tier uses one list, or a
 * built-in default (allow or deny all). The lists the portal made for single tiers become lists of their VPC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_acl_lists', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('vpc_id')->constrained('vpcs')->cascadeOnDelete();
            $table->string('name', 63);
            $table->string('description', 255)->nullable();
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('provider_acl_list_id', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['vpc_id', 'status']);
        });
        Schema::table('network_acl_rules', function (Blueprint $table): void {
            $table->foreignUuid('acl_list_id')->nullable()->constrained('network_acl_lists')->cascadeOnDelete();
            $table->uuid('network_id')->nullable()->change();
        });
        Schema::table('networks', function (Blueprint $table): void {
            $table->foreignUuid('acl_list_id')->nullable()->constrained('network_acl_lists')->nullOnDelete();
            $table->string('acl_default', 5)->nullable();   // with no list: null (allow all) | deny
        });

        // Each tier's own list becomes a list of its VPC.
        foreach (DB::table('networks')->whereNotNull('vpc_id')->whereNotNull('provider_acl_list_id')->get() as $tier) {
            $id = (string) Str::uuid7();
            $ready = in_array($tier->acl_state, ['custom', 'replacing'], true);
            DB::table('network_acl_lists')->insert(['id' => $id, 'organization_id' => $tier->organization_id, 'vpc_id' => $tier->vpc_id, 'name' => "{$tier->name}-acl",
                'status' => $ready ? 'ready' : 'creating', 'provider_acl_list_id' => $tier->provider_acl_list_id, 'provider_job_id' => $ready ? null : $tier->acl_job_id,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('network_acl_rules')->where('network_id', $tier->id)->update(['acl_list_id' => $id]);
            DB::table('networks')->where('id', $tier->id)->update(['acl_list_id' => $id, 'acl_state' => $tier->acl_state === 'replacing' ? 'replacing' : ($ready ? null : 'waiting'),
                'acl_job_id' => $tier->acl_state === 'replacing' ? $tier->acl_job_id : null]);
        }
    }

    public function down(): void
    {
        Schema::table('networks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('acl_list_id');
            $table->dropColumn('acl_default');
        });
        Schema::table('network_acl_rules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('acl_list_id');
        });
        Schema::dropIfExists('network_acl_lists');
    }
};
