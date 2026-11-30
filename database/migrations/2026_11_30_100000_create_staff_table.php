<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Staff of the operator for the admin panel: their own accounts, password resets and authenticator-app MFA. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email', 320)->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->timestampTz('last_signed_in_at')->nullable();
            $table->rememberToken();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE staff ADD CONSTRAINT staff_email_lower_chk CHECK (email = lower(email))');

        Schema::create('staff_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email', 320)->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_password_reset_tokens');
        Schema::dropIfExists('staff');
    }
};
