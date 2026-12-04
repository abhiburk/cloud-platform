<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The plan a volume is moving to while CloudStack changes its disk offering ('custom': off its plan, to a custom size). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->string('plan_change', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('volumes', fn (Blueprint $table) => $table->dropColumn('plan_change'));
    }
};
