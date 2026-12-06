<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\ObjectStorage\Application\BucketBilling;
use Modules\ObjectStorage\Application\Buckets;
use Modules\ObjectStorage\Domain\Bucket;
use Modules\ObjectStorage\Http\BucketJson;
use Modules\ObjectStorage\Http\Requests\BucketRequest;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Buckets (docs/OBJECT_STORAGE.md): options, list, create, show, change, delete, the S3 keys. */
final readonly class BucketController
{
    public function __construct(private Buckets $buckets) {}

    /** Where a bucket can be made: offered regions with an object store. */
    public function options(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $regions = ! CloudService::offered(Buckets::SERVICE) ? [] : array_values(Region::query()->offered()->orderBy('sort')->get()
            ->filter(fn (Region $r): bool => $this->buckets->objectStore($r) !== null)
            ->map(static fn (Region $r): array => ['id' => $r->id, 'name' => $r->name, 'country_code' => $r->country_code])->all());

        // The price of stored data for this account (CloudBill's quote): per GB an hour and about a month; null when free.
        $price = null;
        $reference = BucketBilling::charge()?->priceReference();
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($reference !== null && $profile !== null) {
            try {
                $quoted = app(Prices::class)->quote($profile, ['gb' => $reference])['gb'] ?? null;
                $price = $quoted === null ? null : ['per_gb_hour' => $quoted['amount'], 'per_gb_month' => $quoted['monthly']];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return new JsonResponse(['data' => ['regions' => $regions,
            /** Stored data's price for this account (null: free, or prices unavailable). */
            'price' => $price]]);
    }

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $scope = Membership::of($request, $organization)->projectIds();
        $list = Bucket::query()->with('region')->where('organization_id', $organization->id)->when($scope !== null, fn ($q) => $q->whereIn('project_id', $scope))
            ->where(fn ($q) => $q->whereNotIn('status', ['deleted', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))->latest()->limit(200)->get()
            ->map(fn (Bucket $b): Bucket => $b->status === 'creating' ? $this->buckets->refresh($b) : $b);

        return new JsonResponse(['data' => array_values($list->map(static fn (Bucket $b): array => BucketJson::of($b))->all())]);
    }

    /** Creates a bucket (only while CloudBill says the account is ready: `billing.ready`). */
    public function store(BucketRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $project = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        $bucket = $this->buckets->create($organization, $this->user($request), ['name' => $request->string('name')->toString(), 'region_id' => $request->string('region_id')->toString(),
            'quota_gb' => $request->filled('quota_gb') ? $request->integer('quota_gb') : null, 'policy' => $request->string('policy', 'private')->toString(),
            'versioning' => $request->boolean('versioning'), 'project_id' => $project]);

        return new JsonResponse(['data' => BucketJson::of($bucket->load('region'))], 201);
    }

    public function show(Request $request, Organization $organization, string $bucket): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => BucketJson::of($this->buckets->refresh($this->find($request, $organization, $bucket))->load('region'))]);
    }

    public function update(Request $request, Organization $organization, string $bucket): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['quota_gb' => ['nullable', 'integer', 'between:1,100000'], 'policy' => ['required', 'in:private,public'], 'versioning' => ['required', 'boolean']]);
        $found = $this->buckets->update($this->find($request, $organization, $bucket), $request->filled('quota_gb') ? $request->integer('quota_gb') : null,
            $request->string('policy')->toString(), $request->boolean('versioning'));

        return new JsonResponse(['data' => BucketJson::of($found->load('region'))]);
    }

    public function destroy(Request $request, Organization $organization, string $bucket): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $bucket);
        if ($request->input('confirm_name') !== $found->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type the bucket's name, {$found->name}, to confirm."]);
        }

        return new JsonResponse(['data' => BucketJson::of($this->buckets->delete($found)->load('region'))]);
    }

    /** The organization's S3 endpoint and keys (one pair for all its buckets in this cloud). */
    public function credentials(Request $request, Organization $organization, string $bucket): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => ['object' => 'bucket_credentials', ...$this->buckets->credentials($this->find($request, $organization, $bucket))]]);
    }

    private function find(Request $request, Organization $organization, string $id): Bucket
    {
        $found = Bucket::query()->with('region')->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->project_id);

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new \LogicException('Route requires a signed-in user.');
    }
}
