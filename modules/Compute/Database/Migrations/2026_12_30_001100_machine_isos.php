<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The ISO in a machine's CD drive (Compute → ISO library): one of the region's offered ISOs, attached and detached
 * by jobs. Free. The 'isos' cloud service starts off; staff turn it on and choose the ISOs per region.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->string('iso_id', 100)->nullable();
            $table->string('iso_name')->nullable();
            $table->string('iso_status', 20)->nullable();   // attaching | attached | detaching
            $table->string('iso_job_id', 100)->nullable();
            $table->string('iso_failure', 500)->nullable();
        });
        $now = now();
        DB::table('cloud_services')->insertOrIgnore(['key' => 'isos', 'is_enabled' => false, 'sort' => 33, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        DB::table('cloud_services')->where('key', 'isos')->delete();
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn(['iso_id', 'iso_name', 'iso_status', 'iso_job_id', 'iso_failure']);
        });
    }
};
