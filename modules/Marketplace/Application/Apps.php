<?php

declare(strict_types=1);

namespace Modules\Marketplace\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Size;
use Modules\Marketplace\Domain\App;
use Modules\Marketplace\Domain\AppVersion;

/**
 * Marketplace apps (docs/MARKETPLACE.md): staff save them with a startup script (each change a new version); a
 * machine ordered with one gets its image checked against the app's requirements and the script, its placeholders
 * filled, run on first boot. Nothing is managed after the install.
 */
final class Apps
{
    /** CloudStack takes 32 KB of base64 user data; an app's script leaves room for the SSH key part. */
    public const int MAX_SCRIPT_BYTES = 16384;

    /** Placeholders a script may use, filled per machine before it is sent. */
    public const array SCRIPT_PLACEHOLDERS = ['machine_name', 'hostname', 'username', 'organization'];

    /** Why a script is refused (cloud-init / cloudbase-init formats, the size limit), or null when it is fine. */
    public static function scriptProblem(string $script): ?string
    {
        $first = strtok(ltrim($script), "\n") ?: '';
        if (! str_starts_with($first, '#cloud-config') && ! str_starts_with($first, '#!') && ! str_starts_with($first, '#ps1') && ! str_starts_with($first, '<powershell>')) {
            return 'Start with #cloud-config, a #! line (e.g. #!/bin/bash), #ps1_sysnative or <powershell>: that is how cloud-init and cloudbase-init know what it is.';
        }
        if (strlen($script) > self::MAX_SCRIPT_BYTES) {
            return 'At most 16 KB.';
        }

        return null;
    }

    /** Saves the script as a new version when it changed; returns the latest version. */
    public function saveScript(App $app, string $script, string $staffName): AppVersion
    {
        $script = str_replace("\r\n", "\n", $script);
        if (($problem = self::scriptProblem($script)) !== null) {
            throw ValidationException::withMessages(['script' => $problem]);
        }

        return DB::transaction(function () use ($app, $script, $staffName): AppVersion {
            App::query()->whereKey($app->id)->lockForUpdate()->first();
            $latest = $app->latestVersion();
            if ($latest !== null && $latest->script_sha256 === hash('sha256', $script)) {
                return $latest;
            }

            return AppVersion::query()->create(['marketplace_app_id' => $app->id, 'version' => ($latest->version ?? 0) + 1, 'script' => $script,
                'script_sha256' => hash('sha256', $script), 'created_by' => $staffName, 'created_at' => now()]);
        });
    }

    /** @param  list<string>  $imageNames */
    public function setImages(App $app, array $imageNames): void
    {
        DB::transaction(function () use ($app, $imageNames): void {
            DB::table('marketplace_app_images')->where('marketplace_app_id', $app->id)->delete();
            foreach (array_unique($imageNames) as $name) {
                DB::table('marketplace_app_images')->insert(['marketplace_app_id' => $app->id, 'image_name' => $name]);
            }
        });
    }

    /**
     * Checks an app ordered with a machine against what is ordered; refuses on `app_id` with the reason.
     *
     * @return array{0: App, 1: AppVersion}
     */
    public function forMachine(string $appId, Image $image, Size $size, ?int $bootDiskGb, bool $publicIp): array
    {
        $app = App::query()->where('is_enabled', true)->find($appId) ?? throw ValidationException::withMessages(['app_id' => 'Choose one of the marketplace apps on offer.']);
        $version = $app->latestVersion() ?? throw ValidationException::withMessages(['app_id' => "{$app->name} is not ready to install yet."]);
        $refuse = static fn (string $why): ValidationException => ValidationException::withMessages(['app_id' => "{$app->name} {$why}"]);
        if (! in_array($image->name, $app->imageNames(), true)) {
            throw $refuse('runs on '.implode(' or ', $app->imageNames()).'.');
        }
        if (! $image->userDataSupported()) {
            throw $refuse('needs an image that runs a startup script.');
        }
        if ($app->min_vcpus !== null && $size->cpu < $app->min_vcpus) {
            throw $refuse("needs at least {$app->min_vcpus} vCPU".($app->min_vcpus === 1 ? '' : 's').'.');
        }
        if ($app->min_memory_mb !== null && $size->memory_mb < $app->min_memory_mb) {
            throw $refuse('needs at least '.self::gb($app->min_memory_mb).' of memory.');
        }
        $disk = $size->disk_gb > 0 ? $size->disk_gb : ($bootDiskGb ?? 0);
        if ($app->min_disk_gb !== null && $disk < $app->min_disk_gb) {
            throw $refuse("needs a boot disk of at least {$app->min_disk_gb} GB.");
        }
        if ($app->needs_public_ip && ! $publicIp) {
            throw $refuse('needs a public IPv4 address.');
        }

        return [$app, $version];
    }

    /** @param  array<string, string>  $values  placeholder → value */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static fn (array $m): string => $values[$m[1]] ?? $m[0], $text);
    }

    /**
     * Apps on offer, with the catalogue images they can run on right now (enabled, in an offered region).
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        $offered = Image::query()->where('is_enabled', true)->whereNull('missing_at')->whereHas('region', fn ($q) => $q->where('is_enabled', true))->get();
        $apps = [];
        foreach (App::query()->with('addon')->where('is_enabled', true)->orderBy('sort')->orderBy('name')->get() as $app) {
            $images = array_values(array_filter($app->imageNames(), fn (string $name): bool => $offered->contains(fn (Image $i): bool => $i->name === $name && $i->userDataSupported())));
            if ($images === [] || $app->latestVersion() === null) {
                continue;   // nothing it can be made on, or no script yet
            }
            $apps[] = self::json($app, $images);
        }

        return $apps;
    }

    /**
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    public static function json(App $app, array $images, bool $full = false): array
    {
        return ['id' => $app->id, 'slug' => $app->slug, 'name' => $app->name, 'summary' => $app->summary, 'category' => $app->category,
            'category_name' => App::CATEGORIES[$app->category] ?? $app->category, 'logo_url' => $app->logoUrl(), 'images' => $images,
            'requirements' => ['vcpus' => $app->min_vcpus, 'memory_mb' => $app->min_memory_mb, 'disk_gb' => $app->min_disk_gb, 'public_ip' => $app->needs_public_ip],
            'ports' => $app->ports, 'install_minutes' => $app->install_minutes,
            // A paid add-on suggested with it, when offered (its code; prices are in the catalog's add-ons).
            'addon' => $app->addon?->is_enabled === true ? $app->addon->code : null,
            ...($full ? ['description' => $app->description, 'after_install' => $app->after_install] : [])];
    }

    private static function gb(int $mb): string
    {
        return rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB';
    }
}
