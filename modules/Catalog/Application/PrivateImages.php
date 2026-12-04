<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ImageUpload;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\RegisterImage;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * An organization's own templates and ISOs (docs/IMAGES.md; CloudStack's Images → Templates / ISOs, register from URL
 * or upload from the computer): private images in one region, made in the organization's cloud account or project.
 * Ready once the cloud has the file; then machines can be made from them. Their storage is billed per GB-hour when
 * staff price "Template and ISO storage" (kind image_storage); otherwise free.
 */
final readonly class PrivateImages
{
    public const int MAX_PER_ORGANIZATION = 20;

    public function __construct(private Connections $connections, private Ordering $ordering, private BillableResources $billing) {}

    /**
     * The portal operating system (and so its icon) for a cloud OS type: the one asked for, else the one whose name the
     * OS type's mentions (the longest: "Red Hat Enterprise Linux" before "Linux"), else none (a plain icon).
     */
    public static function operatingSystemFor(string $osTypeName, ?string $chosenId = null): ?OperatingSystem
    {
        if ($chosenId !== null) {
            return OperatingSystem::query()->find($chosenId) ?? throw ValidationException::withMessages(['operating_system_id' => 'Choose one of the operating systems.']);
        }
        $name = strtolower($osTypeName);

        return OperatingSystem::query()->get()->filter(fn (OperatingSystem $os): bool => $os->name !== '' && str_contains($name, strtolower($os->name)))
            ->sortByDesc(fn (OperatingSystem $os): int => mb_strlen($os->name))->first();
    }

    /** Whether staff priced template and ISO storage (otherwise it is free). */
    public static function billed(): bool
    {
        return Extra::query()->where('kind', 'image_storage')->where('is_enabled', true)->first()?->priceReference() !== null;
    }

    /** The storage price per GB on this account, when staff priced it (null: free). */
    public function price(BillingProfile $profile, int $sizeGb = 1): ?PriceReference
    {
        $reference = Extra::query()->where('kind', 'image_storage')->where('is_enabled', true)->first()?->priceReference()?->times(max(1, $sizeGb));

        return $reference === null ? null : $this->ordering->first($profile, [$reference]);
    }

    /**
     * @param  array{kind: 'template'|'iso', name: string, description: ?string, os_type_id: string, format: string, url: ?string, checksum: ?string, password_enabled: bool, ssh_key_enabled: bool, default_username: ?string, operating_system_id?: ?string}  $input
     * @return array{0: Image, 1: ImageUpload|null} the image and, for an upload, where the browser sends the file
     */
    public function register(Organization $organization, User $user, string $projectId, Region $region, array $input): array
    {
        $cloud = $this->connections->forOrganization($region->id, 'virtual_machines', $organization->id, $projectId);
        $osName = collect($this->osTypes($region))->firstWhere('id', $input['os_type_id'])['name'] ?? throw ValidationException::withMessages(['os_type_id' => 'Choose one of the OS types.']);
        $iso = $input['kind'] === 'iso';
        $hypervisor = $iso ? null : $this->connections->forRegion($region->id)->zoneHypervisor($region->provider_zone_id);
        if (! $iso && $hypervisor === null) {
            throw ValidationException::withMessages(['region_id' => 'This region can\'t take templates yet (its cloud reports no hypervisor). Choose another region.']);
        }
        $request = new RegisterImage($input['kind'], $input['name'], $input['description'], $region->provider_zone_id, $input['os_type_id'], $iso ? 'ISO' : $input['format'], $hypervisor,
            $input['url'], $input['checksum'], $input['password_enabled'], $input['ssh_key_enabled']);

        return DB::transaction(function () use ($organization, $user, $projectId, $region, $input, $cloud, $osName, $request, $iso, $hypervisor): array {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = Image::query()->where('organization_id', $organization->id)->whereIn('status', ['registering', 'ready', 'deleting'])->get(['name', 'kind', 'project_id']);
            if ($live->count() >= self::MAX_PER_ORGANIZATION) {
                throw ValidationException::withMessages(['name' => 'An organization keeps up to '.self::MAX_PER_ORGANIZATION.' templates and ISOs. Delete one first.']);
            }
            if ($live->contains(fn (Image $i): bool => $i->name === $input['name'] && $i->kind === $input['kind'] && $i->project_id === $projectId)) {
                throw ValidationException::withMessages(['name' => 'This project already has one with this name.']);
            }
            try {
                [$id, $upload] = $input['url'] === null ? [($u = $cloud->imageUpload($request))->id, $u] : [$cloud->registerImage($request), null];
            } catch (ProviderError $error) {
                throw ValidationException::withMessages([$input['url'] === null ? 'name' : 'url' => $error->getMessage()]);
            }
            $os = self::operatingSystemFor($osName, $input['operating_system_id'] ?? null);
            $windows = $os !== null ? $os->family === 'windows' : str_contains(strtolower($osName), 'windows');
            $image = Image::query()->create(['organization_id' => $organization->id, 'project_id' => $projectId, 'kind' => $input['kind'], 'status' => 'registering', 'name' => $input['name'],
                'description' => $input['description'], 'os_family' => $windows ? 'windows' : 'linux', 'os_name' => $osName, 'operating_system_id' => $os?->id, 'min_disk_gb' => $iso ? 10 : 1, 'is_enabled' => true, 'sort' => 0,
                'source' => $input['url'] === null ? 'upload' : 'url', 'format' => $request->format, 'hypervisor' => $hypervisor, 'provider_os_type_id' => $input['os_type_id'],
                'password_enabled' => $iso ? false : $input['password_enabled'], 'password_reset' => $iso ? false : $input['password_enabled'],
                'ssh_key_method' => $iso || ! $input['ssh_key_enabled'] ? 'none' : 'provider', 'default_username' => $input['default_username'],
                'provider_account' => $this->connections->accountOf($region->id, 'virtual_machines', $organization->id),
                'provider_project' => $this->connections->projectOf($region->id, 'virtual_machines', $projectId), 'created_by' => $user->id]);
            ProductOffering::query()->create(['product_type' => ProductOffering::IMAGE, 'product_id' => $image->id, 'region_id' => $region->id, 'offering_id' => $id, 'details' => ['name' => $image->name]]);

            return [$image, $upload];
        });
    }

    /**
     * A template made in the cloud from one of the organization's disks (a volume snapshot, or a stopped machine's boot
     * disk: CloudStack createTemplate), in the cloud account or project that owns the disk, and its region. Then like
     * any of its templates: ready once the cloud has made it, billed for its storage, used to make machines.
     *
     * @param  'snapshot'|'volume'  $from
     * @param  array{name: string, description: ?string, os_type_id: string, password_enabled: bool, ssh_key_enabled: bool, default_username: ?string, operating_system_id?: ?string}  $input
     */
    public function fromDisk(Organization $organization, User $user, string $projectId, Region $region, ?string $account, ?string $project, string $from, string $sourceId, array $input): Image
    {
        $osName = collect($this->osTypes($region))->firstWhere('id', $input['os_type_id'])['name'] ?? throw ValidationException::withMessages(['os_type_id' => 'Choose one of the OS types.']);
        $cloud = $this->connections->forOwner($region->id, 'virtual_machines', $organization->id, $account, $project);

        return DB::transaction(function () use ($organization, $user, $projectId, $region, $account, $project, $from, $sourceId, $input, $osName, $cloud): Image {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = Image::query()->where('organization_id', $organization->id)->whereIn('status', ['registering', 'ready', 'deleting'])->get(['name', 'kind', 'project_id']);
            if ($live->count() >= self::MAX_PER_ORGANIZATION) {
                throw ValidationException::withMessages(['name' => 'An organization keeps up to '.self::MAX_PER_ORGANIZATION.' templates and ISOs. Delete one first.']);
            }
            if ($live->contains(fn (Image $i): bool => $i->name === $input['name'] && $i->kind === 'template' && $i->project_id === $projectId)) {
                throw ValidationException::withMessages(['name' => 'This project already has a template with this name.']);
            }
            try {
                $job = $cloud->createTemplateFrom($from, $sourceId, $input['name'], $input['description'], $input['os_type_id'], $input['password_enabled'], $input['ssh_key_enabled']);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }
            $os = self::operatingSystemFor($osName, $input['operating_system_id'] ?? null);
            $image = Image::query()->create(['organization_id' => $organization->id, 'project_id' => $projectId, 'kind' => 'template', 'status' => 'registering', 'name' => $input['name'],
                'description' => $input['description'], 'os_family' => ($os->family ?? (str_contains(strtolower($osName), 'windows') ? 'windows' : 'linux')) === 'windows' ? 'windows' : 'linux',
                'os_name' => $osName, 'operating_system_id' => $os?->id, 'min_disk_gb' => 1, 'is_enabled' => true, 'sort' => 0, 'source' => $from, 'provider_os_type_id' => $input['os_type_id'],
                'password_enabled' => $input['password_enabled'], 'password_reset' => $input['password_enabled'], 'ssh_key_method' => $input['ssh_key_enabled'] ? 'provider' : 'none',
                'default_username' => $input['default_username'], 'provider_account' => $account, 'provider_project' => $project, 'created_by' => $user->id]);
            ProductOffering::query()->create(['product_type' => ProductOffering::IMAGE, 'product_id' => $image->id, 'region_id' => $region->id, 'offering_id' => $job->resourceId, 'details' => ['name' => $image->name]]);

            return $image;
        });
    }

    /** Renames it, sets its description and OS type, here and in the cloud. */
    public function update(Image $image, string $name, ?string $description, string $osTypeId, ?string $operatingSystemId = null): Image
    {
        $image = $this->settle($image);
        if (! in_array($image->status, ['registering', 'ready'], true)) {
            throw new ConflictHttpException("It is {$image->status}; it can't be edited now.");
        }
        [$region, $id] = $this->place($image);
        $osName = collect($this->osTypes($region))->firstWhere('id', $osTypeId)['name'] ?? throw ValidationException::withMessages(['os_type_id' => 'Choose one of the OS types.']);
        if (Image::query()->where('organization_id', $image->organization_id)->where('project_id', $image->project_id)->where('kind', $image->kind)
            ->whereIn('status', ['registering', 'ready'])->whereKeyNot($image->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'This project already has one with this name.']);
        }
        try {
            $this->cloud($region)->updateImage($image->kind, $id, $name, $description, $osTypeId);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['name' => $error->getMessage()]);
        }
        $os = self::operatingSystemFor($osName, $operatingSystemId);
        $image->forceFill(['name' => $name, 'description' => $description, 'provider_os_type_id' => $osTypeId, 'os_name' => $osName, 'operating_system_id' => $os?->id,
            'os_family' => $os !== null ? ($os->family === 'windows' ? 'windows' : 'linux') : (str_contains(strtolower($osName), 'windows') ? 'windows' : 'linux')])->save();

        return $image;
    }

    /** Deletes it in the cloud; machines made from it keep running. Its charges stop. */
    public function delete(Image $image): Image
    {
        $image = $this->settle($image);
        if (! in_array($image->status, ['registering', 'ready', 'failed'], true)) {
            throw new ConflictHttpException("It is {$image->status}.");
        }
        [$region, $id] = $this->place($image);
        try {
            $job = $this->cloud($region)->deleteImage($image->kind, $id);
            for ($try = 0; $try < 20 && ! ($done = $this->cloud($region)->job($job->id))->isFinished(); $try++) {
                usleep(500_000);
            }
            if (isset($done) && $done->status === 'failed' && $image->status !== 'failed') {
                // CloudStack keeps an upload that hasn't arrived until its upload window ends.
                throw new ConflictHttpException($image->source === 'upload' && $image->status === 'registering'
                    ? 'Its upload window is still open: delete it once the upload ends or the window closes (about an hour).' : (string) $done->error);
            }
        } catch (ProviderError $error) {
            if ($image->status !== 'failed') {
                throw new ConflictHttpException($error->getMessage());
            }
        }
        $image->forceFill(['status' => 'deleted', 'is_enabled' => false, 'removed_at' => now()])->save();
        $this->syncBilling($image);

        return $image;
    }

    /** Moves a registering image on (ready with its size, or failed); notices one gone from the cloud. Bills a ready one. */
    public function settle(Image $image): Image
    {
        if (in_array($image->status, ['registering', 'ready'], true)) {
            try {
                [$region, $id] = $this->place($image);
                $cloud = $this->cloud($region);
                $now = $cloud->imageStatus($image->kind, $id);
                if ($now === null) {
                    $image->forceFill($image->status === 'ready' ? ['status' => 'deleted', 'is_enabled' => false, 'removed_at' => now()]
                        : ['status' => 'failed', 'failure_message' => 'The cloud could not make it (its storage may be busy or down). Delete it and try again, or ask us.'])->save();
                } elseif ($image->status === 'registering' && $now->ready) {
                    $profile = BillingProfile::query()->where('organization_id', (string) $image->organization_id)->firstOrFail();
                    $image->forceFill(['status' => 'ready', 'size_gb' => max(1, $now->sizeGb), 'ready_at' => now(), 'failure_message' => null,
                        'price_reference' => $this->price($profile, max(1, $now->sizeGb))?->toArray()])->save();
                } elseif ($image->status === 'registering' && $now->failed) {
                    $image->forceFill(['status' => 'failed', 'failure_message' => mb_substr($now->status, 0, 500)])->save();
                }
            } catch (ProviderError $error) {
                report($error);
            }
        }
        $this->syncBilling($image);

        return $image;
    }

    public function settleAll(): int
    {
        $images = Image::query()->whereNotNull('organization_id')->where(fn ($q) => $q->whereIn('status', ['registering', 'ready'])
            ->orWhere(fn ($x) => $x->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ($images as $image) {
            try {
                $this->settle($image);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $images->count();
    }

    /**
     * The OS types to register templates and ISOs with (the region's cloud's, cached a day).
     *
     * @return list<array{id: string, name: string}>
     */
    public function osTypes(Region $region): array
    {
        /** @var list<array{id: string, name: string}> */
        return cache()->remember("os-types:{$region->connection_id}", now()->addDay(), fn (): array => $this->cloud($region)->osTypes());
    }

    /** Registers a ready, priced image's storage with CloudBill, and ends it once deleted; retried by the sync. */
    private function syncBilling(Image $image): void
    {
        $reference = $image->price_reference;
        try {
            if ($reference !== null && $image->ready_at !== null && $image->billed_at === null) {
                $profile = BillingProfile::query()->where('organization_id', (string) $image->organization_id)->firstOrFail();
                $this->billing->register($profile, 'storage.image', $image->id, $reference['offering'], "{$image->name} ({$image->size_gb} GB ".($image->kind === 'iso' ? 'ISO' : 'template').')',
                    $image->ready_at, ['project_id' => (string) $image->project_id, 'kind' => $image->kind], $reference['billing_cycle'], $reference['quantity'] ?? (string) $image->size_gb);
                $image->forceFill(['billed_at' => now()])->save();
            }
            if ($image->status === 'deleted' && $image->billed_at !== null && $image->billing_ended_at === null) {
                $this->billing->terminate('storage.image', $image->id, $image->removed_at ?? now());
                $image->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return array{0: Region, 1: string} the image's region and its id in the cloud */
    private function place(Image $image): array
    {
        $offering = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('product_id', $image->id)->firstOrFail();

        return [Region::query()->findOrFail($offering->region_id), $offering->offering_id];
    }

    private function cloud(Region $region): CloudProvider
    {
        return $this->connections->forRegion($region->id);
    }
}
