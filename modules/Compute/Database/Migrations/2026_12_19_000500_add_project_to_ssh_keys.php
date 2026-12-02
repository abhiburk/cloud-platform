<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An SSH key is the whole organization's (null) or one project's (docs/OPEN_ITEMS.md #7). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ssh_keys', function (Blueprint $table): void {
            $table->foreignUuid('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ssh_keys', fn (Blueprint $table) => $table->dropConstrainedForeignId('project_id'));
    }
};
