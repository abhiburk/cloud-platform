<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A network type can be free (not billed, no CloudBill offering): staff choose which network products are billable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->boolean('is_free')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->dropColumn('is_free');
        });
    }
};
