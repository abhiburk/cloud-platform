<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a template supports, set by staff per image (docs/MARKETPLACE.md): how one signs in (protocol, port, default
 * user), whether a password is set at creation and can be reset, how an SSH key reaches the machine (the cloud's own
 * key pair, or the startup script), and whether it runs a startup script (cloud-init / cloudbase-init). Null: the
 * default for its OS family (Image::*()), so existing images keep behaving as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_images', function (Blueprint $t): void {
            $t->string('login_protocol', 8)->nullable();        // ssh | rdp
            $t->unsignedInteger('login_port')->nullable();
            $t->string('default_username', 32)->nullable();
            $t->boolean('password_enabled')->nullable();
            $t->boolean('password_reset')->nullable();
            $t->string('ssh_key_method', 16)->nullable();       // provider | user_data | none
            $t->boolean('user_data_supported')->nullable();
            $t->string('os_version', 60)->nullable();           // shown to customers, e.g. "24.04 LTS"
        });
    }

    public function down(): void
    {
        Schema::table('catalog_images', fn (Blueprint $t) => $t->dropColumn(['login_protocol', 'login_port', 'default_username', 'password_enabled', 'password_reset',
            'ssh_key_method', 'user_data_supported', 'os_version']));
    }
};
