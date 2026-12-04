<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A network's and a VPC's description (CloudStack's display text). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['networks', 'vpcs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('description', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['networks', 'vpcs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('description');
            });
        }
    }
};
