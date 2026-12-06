<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Customers' object storage buckets (docs/OBJECT_STORAGE.md), and a limit of 10 per organization to start with. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buckets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $t->foreignUuid('region_id')->constrained('catalog_regions');
            $t->string('name', 63);
            $t->string('status', 20);                            // creating | ready | deleted | failed
            $t->string('provider_bucket_id')->nullable();
            $t->string('provider_job_id')->nullable();
            $t->string('provider_account')->nullable();
            $t->string('provider_project')->nullable();
            $t->string('object_store_id')->nullable();
            $t->unsignedInteger('quota_gb')->nullable();
            $t->string('policy', 10)->default('private');        // private | public (anyone can read)
            $t->boolean('versioning')->default(false);
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->timestampTz('size_read_at')->nullable();
            $t->string('url')->nullable();                       // the S3 address of the bucket
            $t->string('failure_message', 500)->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('ready_at')->nullable();
            $t->timestampTz('billed_at')->nullable();
            $t->timestampTz('billing_ended_at')->nullable();
            $t->timestampTz('deleted_at')->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX buckets_live_name_unique ON buckets (organization_id, name) WHERE status NOT IN ('deleted', 'failed')");
        foreach (DB::table('quota_tiers')->pluck('id') as $tier) {
            DB::table('quota_tier_limits')->insertOrIgnore(['id' => (string) Str::uuid7(), 'quota_tier_id' => $tier, 'resource' => 'storage.buckets', 'region_id' => null,
                'limit' => 10, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('quota_tier_limits')->where('resource', 'storage.buckets')->delete();
        Schema::dropIfExists('buckets');
    }
};
