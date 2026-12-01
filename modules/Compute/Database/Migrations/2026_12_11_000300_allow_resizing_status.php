<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Machines and volumes can be resizing (D2). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE machines DROP CONSTRAINT machines_status_chk');
        DB::statement("ALTER TABLE machines ADD CONSTRAINT machines_status_chk CHECK (status IN ('provisioning','running','starting','stopping','stopped','rebooting','destroying','destroyed','failed','resizing'))");
        DB::statement('ALTER TABLE volumes DROP CONSTRAINT volumes_status_chk');
        DB::statement("ALTER TABLE volumes ADD CONSTRAINT volumes_status_chk CHECK (status IN ('creating','available','attaching','attached','detaching','deleting','deleted','failed','resizing'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE machines DROP CONSTRAINT machines_status_chk');
        DB::statement("ALTER TABLE machines ADD CONSTRAINT machines_status_chk CHECK (status IN ('provisioning','running','starting','stopping','stopped','rebooting','destroying','destroyed','failed'))");
        DB::statement('ALTER TABLE volumes DROP CONSTRAINT volumes_status_chk');
        DB::statement("ALTER TABLE volumes ADD CONSTRAINT volumes_status_chk CHECK (status IN ('creating','available','attaching','attached','detaching','deleting','deleted','failed'))");
    }
};
