<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Backups are priced by backup plan (S3d): the service's own per-GB charge goes. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('cloud_service_charges')->where('service_key', 'backups')->delete();
    }

    public function down(): void {}
};
