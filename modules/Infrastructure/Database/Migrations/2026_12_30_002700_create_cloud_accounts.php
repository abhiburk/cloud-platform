<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each organization's own account in each cloud connection (CloudStack: an account in the connection's domain), so what
 * it creates — and account-wide things like VPN users — is its alone. Made on first use; resources made before stay in
 * the connection's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('connection_id')->constrained('connections')->restrictOnDelete();
            $table->string('provider_account', 100);
            $table->timestampsTz();
            $table->unique(['organization_id', 'connection_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_accounts');
    }
};
