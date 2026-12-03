<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An app can suggest a paid add-on (its licence, say): chosen with the app on the create page, the customer can drop it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_apps', function (Blueprint $table): void {
            $table->foreignUuid('addon_extra_id')->nullable()->constrained('catalog_extras')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_apps', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('addon_extra_id');
        });
    }
};
