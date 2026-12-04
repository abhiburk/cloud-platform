<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operating system image customers pick (OS family › OS › version), mapped per region to a template of that
 * zone's cloud (ProductOffering, type image; docs/ADMIN_PLAN.md S3c).
 *
 * @property string $id
 * @property string|null $region_id former region (kept for history)
 * @property string|null $provider_template_id former template (kept for history)
 * @property string|null $os_name its operating system's name (kept in step with it)
 * @property string|null $operating_system_id
 * @property-read OperatingSystem|null $operatingSystem
 * @property string $name
 * @property string $os_family
 * @property string|null $icon_path unused: the icon belongs to the operating system
 * @property int $min_disk_gb
 * @property bool $is_enabled
 * @property int $sort
 * @property string|null $licence_extra_id
 * @property CarbonImmutable|null $missing_at
 * @property string|null $login_protocol ssh | rdp; null: by OS family (loginProtocol())
 * @property int|null $login_port
 * @property string|null $default_username
 * @property bool|null $password_enabled a password is set at creation and shown once
 * @property bool|null $password_reset the password can be reset later
 * @property string|null $ssh_key_method provider (the cloud's key pair) | user_data (the startup script) | none
 * @property bool|null $user_data_supported runs a startup script on first boot (cloud-init / cloudbase-init)
 * @property string|null $os_version
 * @property string|null $organization_id an organization's own template or ISO (docs/IMAGES.md); null: the public catalog's
 * @property string|null $project_id
 * @property 'template'|'iso' $kind
 * @property 'registering'|'ready'|'failed'|'deleting'|'deleted'|null $status a private image's
 * @property string|null $description
 * @property 'url'|'upload'|'snapshot'|'volume'|null $source
 * @property string|null $format
 * @property string|null $hypervisor
 * @property string|null $provider_os_type_id
 * @property int|null $size_gb
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string|null $failure_message
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 */
class Image extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        // The OS decides the family and the name customers see first.
        static::saving(function (Image $image): void {
            if ($image->operating_system_id !== null && $image->isDirty('operating_system_id')) {
                $os = OperatingSystem::query()->find($image->operating_system_id);
                if ($os !== null) {
                    $image->os_family = $os->family;
                    $image->os_name = $os->name;
                }
            }
        });
    }

    protected $table = 'catalog_images';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'min_disk_gb' => 'integer', 'missing_at' => 'immutable_datetime', 'login_port' => 'integer', 'password_enabled' => 'boolean',
            'password_reset' => 'boolean', 'user_data_supported' => 'boolean', 'size_gb' => 'integer', 'price_reference' => 'array', 'ready_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime'];
    }

    // What the template supports: staff's setting, else the default for its OS family (Windows: RDP and a password; others: SSH keys).

    public function windows(): bool
    {
        return $this->os_family === 'windows';
    }

    /** @return 'ssh'|'rdp' */
    public function loginProtocol(): string
    {
        return $this->login_protocol === 'rdp' || ($this->login_protocol === null && $this->windows()) ? 'rdp' : 'ssh';
    }

    public function loginPort(): int
    {
        return $this->login_port ?? ($this->loginProtocol() === 'rdp' ? 3389 : 22);
    }

    public function defaultUsername(): string
    {
        return $this->default_username ?? ($this->windows() ? 'Administrator' : 'root');
    }

    public function passwordEnabled(): bool
    {
        return $this->password_enabled ?? $this->windows();
    }

    public function passwordReset(): bool
    {
        return $this->password_reset ?? $this->passwordEnabled();
    }

    /** @return 'provider'|'user_data'|'none' */
    public function sshKeyMethod(): string
    {
        return in_array($this->ssh_key_method, ['provider', 'user_data', 'none'], true) ? $this->ssh_key_method : ($this->windows() ? 'none' : 'provider');
    }

    public function userDataSupported(): bool
    {
        return $this->user_data_supported ?? true;
    }

    /** @return array{protocol: 'ssh'|'rdp', port: int, username: string, password: bool, password_reset: bool, ssh_key: bool, startup_script: bool, os_version: string|null} for customers */
    public function access(): array
    {
        return ['protocol' => $this->loginProtocol(), 'port' => $this->loginPort(), 'username' => $this->defaultUsername(), 'password' => $this->passwordEnabled(),
            'password_reset' => $this->passwordReset(), 'ssh_key' => $this->sshKeyMethod() !== 'none', 'ssh_key_resettable' => $this->sshKeyMethod() === 'provider', 'startup_script' => $this->userDataSupported(), 'os_version' => $this->os_version];
    }

    /** @return BelongsTo<Extra, $this> the licence this image needs (Windows), billed with the machine */
    public function licence(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'licence_extra_id');
    }

    /** The icon's public URL, or null (the portal falls back to its OS family). */
    /** The icon of its operating system (versions have none of their own). */
    public function iconUrl(): ?string
    {
        $os = $this->relationLoaded('operatingSystem') ? $this->operatingSystem
            : ($this->operating_system_id === null ? null : OperatingSystem::query()->find($this->operating_system_id));

        return $os?->iconUrl();
    }

    /** @return BelongsTo<OperatingSystem, $this> */
    public function operatingSystem(): BelongsTo
    {
        return $this->belongsTo(OperatingSystem::class);
    }

    /** @param  Builder<self>  $query */
    /**
     * Enabled, and with a template in at least one offered region.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOffered(Builder $query): void
    {
        $query->whereNull('organization_id')->where('is_enabled', true)->whereIn('id', ProductOffering::query()->where('product_type', ProductOffering::IMAGE)
            ->whereIn('region_id', Region::query()->offered()->select('id'))->select('product_id'));
    }

    /** The template this image uses in a region (null: not available there). */
    /**
     * The public catalog's images (not an organization's own templates and ISOs).
     *
     * @param  Builder<Image>  $query
     */
    public function scopePublic(Builder $query): void
    {
        $query->whereNull('organization_id');
    }

    /**
     * Offered, or an organization's own ready template or ISO (it can make machines from it).
     *
     * @param  Builder<Image>  $query
     */
    public function scopeUsableBy(Builder $query, string $organizationId): void
    {
        $query->where(function (Builder $q) use ($organizationId): void {
            $q->where(fn (Builder $public) => $this->scopeOffered($public))->orWhere(fn (Builder $own) => $own->where('organization_id', $organizationId)->where('status', 'ready'));
        });
    }

    public function isPrivate(): bool
    {
        return $this->organization_id !== null;
    }

    public function offeringIn(string $regionId): ?ProductOffering
    {
        return ProductOffering::for(ProductOffering::IMAGE, $this->id, $regionId);
    }
}
