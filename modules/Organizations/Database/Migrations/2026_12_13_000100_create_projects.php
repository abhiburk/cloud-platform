<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Projects (docs/CUSTOMER_PLAN.md §7, CloudStack projects): an organization's resources are grouped in projects, one
 * of which ("Default") every organization has. Machines, volumes and networks each belong to one; their names are
 * unique within it. Each member remembers the project they work in (null: all projects).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('description', 500)->nullable();
            $table->string('icon', 30)->default('folder');
            $table->string('color', 20)->default('teal');
            $table->string('icon_path')->nullable();   // an uploaded image instead of the icon
            $table->boolean('is_default')->default(false);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index('organization_id');
        });
        DB::statement('CREATE UNIQUE INDEX projects_name ON projects (organization_id, lower(name))');
        DB::statement('CREATE UNIQUE INDEX projects_one_default ON projects (organization_id) WHERE is_default');

        Schema::table('organization_members', function (Blueprint $table): void {
            $table->foreignUuid('current_project_id')->nullable()->constrained('projects')->nullOnDelete();
        });

        $now = now();
        foreach (DB::table('organizations')->pluck('created_by', 'id') as $organizationId => $createdBy) {
            DB::table('projects')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'name' => 'Default', 'is_default' => true,
                'created_by' => $createdBy, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (['machines' => ['destroyed', 'failed'], 'volumes' => ['deleted', 'failed'], 'networks' => ['deleted']] as $table => $gone) {
            Schema::table($table, function (Blueprint $t): void {
                $t->foreignUuid('project_id')->nullable()->constrained('projects');
            });
            DB::statement("UPDATE {$table} SET project_id = p.id FROM projects p WHERE p.organization_id = {$table}.organization_id AND p.is_default");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN project_id SET NOT NULL");
            DB::statement("CREATE INDEX {$table}_project ON {$table} (project_id)");
            DB::statement("DROP INDEX IF EXISTS {$table}_live_name");
            $list = "'".implode("','", $gone)."'";
            DB::statement("CREATE UNIQUE INDEX {$table}_live_name ON {$table} (project_id, name) WHERE status NOT IN ({$list})");
        }
    }

    public function down(): void
    {
        foreach (['machines' => ['destroyed', 'failed'], 'volumes' => ['deleted', 'failed'], 'networks' => ['deleted']] as $table => $gone) {
            DB::statement("DROP INDEX IF EXISTS {$table}_live_name");
            Schema::table($table, function (Blueprint $t): void {
                $t->dropConstrainedForeignId('project_id');
            });
            $list = "'".implode("','", $gone)."'";
            DB::statement("CREATE UNIQUE INDEX {$table}_live_name ON {$table} (organization_id, name) WHERE status NOT IN ({$list})");
        }
        Schema::table('organization_members', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('current_project_id');
        });
        Schema::dropIfExists('projects');
    }
};
