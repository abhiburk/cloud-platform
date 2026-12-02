<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Project members (docs/OPEN_ITEMS.md #7c): a member (role "member") works in every project (default) or only in the
 * ones listed. Owners, admins and billing members always see every project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_members', function (Blueprint $table): void {
            $table->boolean('all_projects')->default(true);
        });
        Schema::create('member_projects', function (Blueprint $table): void {
            $table->foreignUuid('member_id')->constrained('organization_members')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->primary(['member_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_projects');
        Schema::table('organization_members', fn (Blueprint $table) => $table->dropColumn('all_projects'));
    }
};
