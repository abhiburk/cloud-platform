<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organizations (a customer account: it owns resources and is billed through CloudBill), their members with a role,
 * and invitations by email. The user's current organization is what the portal shows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('organization_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->timestampsTz();
            $table->unique(['organization_id', 'user_id']);
            $table->index('user_id');
        });
        DB::statement("ALTER TABLE organization_members ADD CONSTRAINT organization_members_role_chk CHECK (role IN ('owner','admin','billing','member'))");
        // Exactly one owner per organization (transfers swap roles inside one transaction).
        DB::statement("CREATE UNIQUE INDEX organization_members_one_owner ON organization_members (organization_id) WHERE role = 'owner'");

        Schema::create('organization_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('email', 320);
            $table->string('role', 20);
            $table->string('token_hash', 64)->unique();
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignUuid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE organization_invitations ADD CONSTRAINT organization_invitations_role_chk CHECK (role IN ('admin','billing','member') AND email = lower(email))");
        // One open invitation per email and organization.
        DB::statement('CREATE UNIQUE INDEX organization_invitations_open ON organization_invitations (organization_id, email) WHERE accepted_at IS NULL AND revoked_at IS NULL');

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignUuid('current_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('current_organization_id'));
        Schema::dropIfExists('organization_invitations');
        Schema::dropIfExists('organization_members');
        Schema::dropIfExists('organizations');
    }
};
