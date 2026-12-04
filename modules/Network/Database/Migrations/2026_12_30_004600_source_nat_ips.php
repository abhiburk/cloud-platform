<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An isolated network's source NAT address as a public IP of its own (free, not released): firewall, forwarding, balancing. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->boolean('source_nat')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->dropColumn('source_nat');
        });
    }
};
