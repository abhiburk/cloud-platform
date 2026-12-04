<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The SSH key a reset is putting on the machine: its own once the cloud's job succeeds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('pending_ssh_key_id')->nullable()->constrained('ssh_keys')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pending_ssh_key_id');
        });
    }
};
