<?php

declare(strict_types=1);

namespace Modules\Catalog\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\PrivateImages;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Contracts\ImageUpload;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An organization's own templates and ISOs (docs/IMAGES.md): list, register from a URL or upload, edit, delete. */
final readonly class PrivateImageController
{
    /** Formats a template can be registered in (the zone's hypervisor takes some of them). */
    public const array FORMATS = ['QCOW2', 'RAW', 'VHD', 'VHDX', 'OVA', 'VMDK'];

    public function __construct(private PrivateImages $images) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['kind' => ['sometimes', 'in:template,iso'], 'region_id' => ['sometimes', 'uuid']]);
        $allowed = $member->projectIds();
        $list = Image::query()->where('organization_id', $organization->id)->whereIn('status', ['registering', 'ready', 'failed'])
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))->orderByDesc('created_at')->get();
        $list = $list->map(fn (Image $i): Image => $this->images->settle($i))->filter(fn (Image $i): bool => $i->status !== 'deleted');
        $regions = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->whereIn('product_id', $list->modelKeys())->pluck('region_id', 'product_id');
        if ($request->filled('region_id')) {
            $list = $list->filter(fn (Image $i): bool => $regions[$i->id] === $request->string('region_id')->toString());
        }

        // What their storage costs (shown before one is added): CloudBill's per-GB rate for this account, or free.
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $unit = $profile?->isSetUp() ? $this->images->price($profile, 1) : null;

        return new JsonResponse(['data' => array_values($list->map(fn (Image $i): array => self::json($i, (string) $regions[$i->id]))->all()),
            'meta' => ['formats' => self::FORMATS, 'max' => PrivateImages::MAX_PER_ORGANIZATION,
                /** Whether their storage is billed (staff priced it); false: free. */
                'billed' => PrivateImages::billed(),
                /** The per-GB rate for this account (null: free, or billing not set up yet). */
                'per_gb' => $unit === null ? null : (app(Prices::class)->quote($profile, ['s' => $unit])['s'] ?? null)]]);
    }

    /** The cloud's OS types in a region (for registering). */
    public function osTypes(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['required', 'uuid']]);
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => $this->images->osTypes($region),
            /** The portal's operating systems (icons), to show a template or ISO with. */
            'operating_systems' => array_values(OperatingSystem::query()->orderBy('sort')->orderBy('name')->get()
                ->map(fn (OperatingSystem $os): array => ['id' => $os->id, 'name' => $os->name, 'family' => $os->family])->all())]);
    }

    /** Register from a URL, or (no url) get where the browser uploads the file. */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'kind' => ['required', 'in:template,iso'],
            'region_id' => ['required', 'uuid'],
            'project_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._()-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
            'os_type_id' => ['required', 'string', 'max:100'],
            /** A template's disk format (QCOW2 for KVM); an ISO is ISO. */
            'format' => ['required_if:kind,template', 'nullable', 'in:'.implode(',', self::FORMATS)],
            /** Download from this address; leave it out to upload the file from the browser. */
            'url' => ['nullable', 'url:http,https', 'max:2000'],
            'checksum' => ['nullable', 'string', 'max:200'],
            /** The template sets a password at creation (CloudStack's password script). */
            'password_enabled' => ['sometimes', 'boolean'],
            /** The template takes an SSH key pair from the cloud. */
            'ssh_key_enabled' => ['sometimes', 'boolean'],
            'default_username' => ['nullable', 'string', 'max:32', 'regex:/^[a-z_][a-z0-9_-]*$/'],
            /** The portal's operating system, for its icon; left out: matched from the OS type's name. */
            'operating_system_id' => ['nullable', 'uuid'],
        ]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException('Choose one of the offered regions.');
        $projectId = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        /** @var 'template'|'iso' $kind */
        $kind = $request->string('kind')->toString();
        [$image, $upload] = $this->images->register($organization, $user, $projectId, $region, ['kind' => $kind, 'name' => trim($request->string('name')->toString()),
            'description' => $request->filled('description') ? $request->string('description')->toString() : null, 'os_type_id' => $request->string('os_type_id')->toString(),
            'format' => $request->string('format', 'QCOW2')->toString(), 'url' => $request->filled('url') ? $request->string('url')->toString() : null,
            'checksum' => $request->filled('checksum') ? $request->string('checksum')->toString() : null, 'password_enabled' => $request->boolean('password_enabled'),
            'ssh_key_enabled' => $request->boolean('ssh_key_enabled', true), 'default_username' => $request->filled('default_username') ? $request->string('default_username')->toString() : null,
            'operating_system_id' => $request->filled('operating_system_id') ? $request->string('operating_system_id')->toString() : null]);

        return new JsonResponse(['data' => [...self::json($image, $region->id), 'upload' => $upload === null ? null : self::upload($upload)]], 201);
    }

    public function update(Request $request, Organization $organization, string $image): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._()-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
            'os_type_id' => ['required', 'string', 'max:100'],
            'operating_system_id' => ['nullable', 'uuid'],
        ]);
        $found = $this->find($request, $organization, $image);
        $updated = $this->images->update($found, trim($request->string('name')->toString()), $request->filled('description') ? $request->string('description')->toString() : null,
            $request->string('os_type_id')->toString(), $request->filled('operating_system_id') ? $request->string('operating_system_id')->toString() : null);

        return new JsonResponse(['data' => self::json($updated, $this->regionOf($updated))]);
    }

    public function destroy(Request $request, Organization $organization, string $image): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $this->images->delete($this->find($request, $organization, $image));

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private static function json(Image $i, string $regionId): array
    {
        return ['object' => 'private_image', 'id' => $i->id, 'kind' => $i->kind, 'name' => $i->name, 'description' => $i->description, 'status' => $i->status,
            'busy' => $i->status === 'registering', 'failure_message' => $i->failure_message, 'region_id' => $regionId, 'project_id' => $i->project_id,
            'os_type_id' => $i->provider_os_type_id, 'os_name' => $i->os_name, 'operating_system_id' => $i->operating_system_id, 'icon_url' => $i->iconUrl(), 'os_family' => $i->os_family, 'format' => $i->format, 'source' => $i->source, 'size_gb' => $i->size_gb,
            'password_enabled' => $i->passwordEnabled(), 'ssh_key_method' => $i->sshKeyMethod(), 'default_username' => $i->defaultUsername(),
            'billed' => $i->price_reference !== null, 'created_at' => $i->created_at?->toIso8601ZuluString()];
    }

    /** @return array{url: string, metadata: string, signature: string, expires: string} */
    private static function upload(ImageUpload $u): array
    {
        return ['url' => $u->url, 'metadata' => $u->metadata, 'signature' => $u->signature, 'expires' => $u->expires];
    }

    private function regionOf(Image $image): string
    {
        return (string) ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('product_id', $image->id)->value('region_id');
    }

    private function find(Request $request, Organization $organization, string $id): Image
    {
        $image = Image::query()->where('organization_id', $organization->id)->whereIn('status', ['registering', 'ready', 'failed'])->find($id) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, (string) $image->project_id);

        return $image;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
