<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Portal users (UUID keys, timestamptz), password resets and database sessions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email', 320)->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password');
            $table->string('country_code', 2)->nullable();
            $table->string('mobile', 20)->nullable();
            $table->timestampTz('terms_accepted_at')->nullable();
            $table->string('terms_version', 20)->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestampTz('two_factor_confirmed_at')->nullable();
            $table->rememberToken();
            $table->timestampsTz();
        });
        // Emails are stored lower-cased (Fortify lowercase_usernames); this keeps that true.
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_lower_chk CHECK (email = lower(email))');

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email', 320)->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
