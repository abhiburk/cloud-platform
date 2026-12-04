<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated cloud's machine network interfaces (the first one is the machine's own network). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_vm_nics', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('virtual_machine_id');
            $table->uuid('network_id');
            $table->string('ip_address', 45)->nullable();
            $table->string('mac_address', 17);
            $table->boolean('is_default')->default(false);
            $table->string('state', 12);   // Adding | Active | Removing
            $table->timestampsTz();
            $table->index('virtual_machine_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vm_nics');
    }
};
