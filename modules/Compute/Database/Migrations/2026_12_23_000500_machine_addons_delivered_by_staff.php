<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff set add-ons up, and staff are not portal users: keep their name, as quota decisions do. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_addons', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delivered_by');
        });
        Schema::table('machine_addons', function (Blueprint $table): void {
            $table->string('delivered_by', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machine_addons', function (Blueprint $table): void {
            $table->dropColumn('delivered_by');
        });
        Schema::table('machine_addons', function (Blueprint $table): void {
            $table->foreignUuid('delivered_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }
};
