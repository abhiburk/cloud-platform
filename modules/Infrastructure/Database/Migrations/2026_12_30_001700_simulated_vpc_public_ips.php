<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's VPC public IPs: acquired on a VPC, without a tier until their first rule or static NAT. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sim_public_ips', function (Blueprint $table): void {
            $table->uuid('network_id')->nullable()->change();
            $table->foreignUuid('vpc_id')->nullable()->constrained('sim_vpcs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sim_public_ips', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('vpc_id');
        });
    }
};
