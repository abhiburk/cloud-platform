<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * An operating system customers pick first (Ubuntu, Windows Server…), with its icon; its versions are the images
 * (docs/ADMIN_PLAN.md S3c).
 *
 * @property string $id
 * @property string $name
 * @property string $family linux | windows | bsd | other
 * @property string|null $icon a built-in icon: public/images/os/<icon>.svg
 * @property string|null $icon_path an uploaded icon on the public disk, used first
 * @property int $sort
 */
final class OperatingSystem extends Model
{
    use HasUuids;

    /** The built-in icons (public/images/os). */
    public const array ICONS = ['ubuntu' => 'Ubuntu', 'debian' => 'Debian', 'rockylinux' => 'Rocky Linux', 'almalinux' => 'AlmaLinux', 'centos' => 'CentOS',
        'redhat' => 'Red Hat', 'fedora' => 'Fedora', 'opensuse' => 'openSUSE', 'freebsd' => 'FreeBSD', 'windows' => 'Windows (generic)'];

    protected $table = 'catalog_operating_systems';

    protected $guarded = ['id'];

    /** @return HasMany<Image, $this> its versions */
    public function versions(): HasMany
    {
        return $this->hasMany(Image::class)->orderBy('sort')->orderByDesc('os_version');
    }

    public function iconUrl(): ?string
    {
        return match (true) {
            $this->icon_path !== null => Storage::disk('public')->url($this->icon_path),
            $this->icon !== null && isset(self::ICONS[$this->icon]) => asset("images/os/{$this->icon}.svg"),
            default => null,
        };
    }
}
