<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Operating systems (docs/ADMIN_PLAN.md S3c): customers pick an OS (with its icon), then one of its versions (the
 * images). Seeded with popular systems and versions, all hidden and without templates until staff map them per
 * region. Existing images join their OS by name; the icon belongs to the OS, not to a version.
 */
return new class extends Migration
{
    /** name => [family, built-in icon, versions newest first] */
    private const array SEED = [
        'Ubuntu' => ['linux', 'ubuntu', ['26.04 LTS', '24.04 LTS', '22.04 LTS']],
        'Debian' => ['linux', 'debian', ['13', '12']],
        'Rocky Linux' => ['linux', 'rockylinux', ['10', '9', '8']],
        'AlmaLinux' => ['linux', 'almalinux', ['10', '9', '8']],
        'CentOS Stream' => ['linux', 'centos', ['10', '9']],
        'Red Hat Enterprise Linux' => ['linux', 'redhat', ['10', '9']],
        'Fedora' => ['linux', 'fedora', []],
        'openSUSE Leap' => ['linux', 'opensuse', ['16.0', '15.6']],
        'FreeBSD' => ['bsd', 'freebsd', ['15.0', '14.3']],
        'Windows Server' => ['windows', 'windows', ['2025', '2022', '2019']],
    ];

    public function up(): void
    {
        Schema::create('catalog_operating_systems', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 60)->unique();
            $table->string('family', 30);                      // linux | windows | bsd | other
            $table->string('icon', 40)->nullable();            // a built-in icon (public/images/os/<icon>.svg)
            $table->string('icon_path')->nullable();           // an uploaded one (public disk), used first
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestampsTz();
        });
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->foreignUuid('operating_system_id')->nullable()->constrained('catalog_operating_systems')->restrictOnDelete();
        });

        $now = now();
        $sort = 0;
        $ids = [];
        foreach (self::SEED as $name => [$family, $icon, $versions]) {
            $ids[$name] = (string) Str::uuid7();
            DB::table('catalog_operating_systems')->insert(['id' => $ids[$name], 'name' => $name, 'family' => $family, 'icon' => $icon, 'sort' => ++$sort, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($versions as $i => $version) {
                DB::table('catalog_images')->insertOrIgnore(['id' => (string) Str::uuid7(), 'name' => "{$name} {$version}", 'os_family' => $family, 'os_name' => $name, 'os_version' => $version,
                    'operating_system_id' => $ids[$name], 'min_disk_gb' => $family === 'windows' ? 40 : 10, 'is_enabled' => false, 'sort' => $i + 1, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        // Existing images: their OS by name, or a new OS of that name.
        foreach (DB::table('catalog_images')->whereNull('operating_system_id')->get(['id', 'os_name', 'name', 'os_family']) as $image) {
            $os = (string) ($image->os_name ?? $image->name);
            if (! isset($ids[$os])) {
                $ids[$os] = (string) Str::uuid7();
                DB::table('catalog_operating_systems')->insert(['id' => $ids[$os], 'name' => $os, 'family' => $image->os_family, 'sort' => ++$sort, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('catalog_images')->where('id', $image->id)->update(['operating_system_id' => $ids[$os], 'os_name' => $os]);
        }
    }

    public function down(): void
    {
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('operating_system_id');
        });
        Schema::dropIfExists('catalog_operating_systems');
    }
};
