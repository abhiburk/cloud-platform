<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ACL rules as CloudStack keeps them: ICMP type and code (null: any) and why the rule exists. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_acl_rules', function (Blueprint $table): void {
            $table->smallInteger('icmp_type')->nullable();
            $table->smallInteger('icmp_code')->nullable();
            $table->string('reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_acl_rules', function (Blueprint $table): void {
            $table->dropColumn(['icmp_type', 'icmp_code', 'reason']);
        });
    }
};
