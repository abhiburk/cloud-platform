<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleted projects are kept (deleted_at): the records of what they held (destroyed machines, deleted volumes…) keep
 * pointing at them for billing and history. Names are unique among projects not deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->softDeletesTz();
        });
        DB::statement('DROP INDEX IF EXISTS projects_name');
        DB::statement('CREATE UNIQUE INDEX projects_name ON projects (organization_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('DROP INDEX IF EXISTS projects_one_default');
        DB::statement('CREATE UNIQUE INDEX projects_one_default ON projects (organization_id) WHERE is_default AND deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS projects_one_default');
        DB::statement('CREATE UNIQUE INDEX projects_one_default ON projects (organization_id) WHERE is_default');
        DB::statement('DROP INDEX IF EXISTS projects_name');
        DB::statement('CREATE UNIQUE INDEX projects_name ON projects (organization_id, lower(name))');
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropSoftDeletesTz();
        });
    }
};
