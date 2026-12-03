<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an acquired IP is for: the machine (in the cloud) static NAT points it at, and the sign-in port still to open. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->string('provider_vm_id', 100)->nullable();
            $table->unsignedInteger('open_port')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('public_ips', function (Blueprint $table): void {
            $table->dropColumn(['provider_vm_id', 'open_port']);
        });
    }
};
