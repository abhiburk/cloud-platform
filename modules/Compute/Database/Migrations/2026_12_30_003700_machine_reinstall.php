<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The image a reinstall is putting on the machine: its own (with its licence billing) once the cloud's job is done. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('reinstall_image_id')->nullable()->constrained('catalog_images')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reinstall_image_id');
        });
    }
};
