<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator's customer templates and ISOs: registered from a URL or uploaded, ready a little later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_images', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 8);   // template | iso
            $table->uuid('zone_id');
            $table->string('name');
            $table->string('display_text')->nullable();
            $table->string('os_type_id', 100)->nullable();
            $table->string('format', 10);
            $table->string('account', 100)->nullable();
            $table->uuid('project_id')->nullable();
            $table->boolean('uploaded')->default(false);   // upload: waits for the file
            $table->string('state', 20);                   // Downloading | Ready | Removed
            $table->unsignedInteger('size_gb')->default(0);
            $table->timestampTz('ready_at')->nullable();
            $table->timestampsTz();
        });
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->uuid('boot_iso_id')->nullable();   // deployed from an ISO (it boots from it, onto an empty disk)
        });
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', fn (Blueprint $table) => $table->dropColumn('boot_iso_id'));
        Schema::dropIfExists('sim_images');
    }
};
