<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CloudStack's other customer gateway options: force NAT-traversal encapsulation, and IKEv2 split connections. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vpn_customer_gateways', function (Blueprint $table): void {
            $table->boolean('force_encapsulation')->default(false);
            $table->boolean('split_connections')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('vpn_customer_gateways', function (Blueprint $table): void {
            $table->dropColumn(['force_encapsulation', 'split_connections']);
        });
    }
};
