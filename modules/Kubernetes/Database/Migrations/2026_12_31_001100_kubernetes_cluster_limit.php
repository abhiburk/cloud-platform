<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Every quota tier allows 3 Kubernetes clusters to start with (staff change it per tier or organization). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('quota_tiers')->pluck('id') as $tier) {
            DB::table('quota_tier_limits')->insertOrIgnore(['id' => (string) Str::uuid7(), 'quota_tier_id' => $tier, 'resource' => 'kubernetes.clusters', 'region_id' => null,
                'limit' => 3, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('quota_tier_limits')->where('resource', 'kubernetes.clusters')->delete();
    }
};
