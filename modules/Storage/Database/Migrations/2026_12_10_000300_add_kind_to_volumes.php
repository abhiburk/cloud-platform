<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A volume is a data disk, or a machine's boot disk (created and destroyed with the machine, never detached). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->string('kind', 10)->default('data');
        });
    }

    public function down(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
