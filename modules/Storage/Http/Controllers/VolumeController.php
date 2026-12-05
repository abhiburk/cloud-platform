<?php

declare(strict_types=1);

namespace Modules\Storage\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Coupons;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Quotas\Application\Quotas;
use Modules\Storage\Application\DiskTemplates;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Http\Requests\VolumeRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Volumes: any member sees them; creating, attaching, detaching and deleting needs `resources.manage`. */
final readonly class VolumeController
{
    public function __construct(private Volumes $volumes, private Prices $prices, private Ordering $ordering) {}

    /** The organization's volumes (deleted ones for 7 days), optionally those of one machine, and the storage limit in use. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['virtual_machine_id' => ['nullable', 'uuid'], 'project_id' => ['nullable', 'uuid']]);
        $gone = ['deleted', 'failed'];
        $page = FilteredPage::of($request, Volume::query()->where('organization_id', $organization->id)->when(Membership::of($request, $organization)->projectIds() !== null, fn ($q) => $q->whereIn('project_id', Membership::of($request, $organization)->projectIds() ?? []))->with(['region', 'machine', 'project', 'storageClass'])
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            // A machine's own, including those on their way to it (still being created, then attached).
            ->when($request->filled('virtual_machine_id'), fn ($q) => $q->where(fn ($w) => $w->where('machine_id', $request->string('virtual_machine_id')->toString())
                ->orWhere('attach_to_machine_id', $request->string('virtual_machine_id')->toString())))
            ->where(fn ($q) => $q->whereNotIn('status', $gone)->orWhere('updated_at', '>', now()->subDays(7)))->latest()->orderByDesc('id'), [
                'live' => fn ($q) => $q->whereNotIn('status', $gone),
                'attached' => fn ($q) => $q->where('status', 'attached'),
                'available' => fn ($q) => $q->where('status', 'available'),
                'gone' => fn ($q) => $q->whereIn('status', $gone),
            ]);
        $list = $page->items->map(fn (Volume $v): Volume => $v->status->isBusy() ? $this->volumes->refresh($v)->load(['region', 'machine', 'storageClass']) : $v);
        $prices = $this->priced($organization, $list->values()->all());
        $usedGb = (int) Volume::query()->where('organization_id', $organization->id)->whereNotIn('status', $gone)->sum('size_gb');

        return new JsonResponse(['data' => array_values($list->map(fn (Volume $v): array => self::json($v, $prices[$v->id] ?? null))->all()), 'meta' => $page->meta,
            'limits' => ['max_volume_gb' => app(Quotas::class)->limit($organization->id, 'storage.disk_gb'), 'volume_gb' => $usedGb, 'min_gb' => Volumes::MIN_GB, 'max_gb' => Volumes::MAX_GB]]);
    }

    /** Creates a volume, optionally attaching it to a machine once it exists (`billing.ready`). */
    public function store(VolumeRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        [$volume, $coupon] = app(Coupons::class)->atCheckout(BillingProfile::for($organization), $request->input('coupon'),
            fn (): Volume => $this->volumes->create($organization, $this->user($request), [...$request->volume(), 'project_id' => $this->project($request, $organization)]));
        $volume->load(['region', 'machine', 'storageClass']);

        return new JsonResponse(['data' => [...self::json($volume, $this->priced($organization, [$volume])[$volume->id] ?? null), 'coupon' => $coupon]], 201);
    }

    public function show(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->volumes->refresh($this->find($organization, $volume))->load(['region', 'machine', 'storageClass']);

        return new JsonResponse(['data' => self::json($found, $this->priced($organization, [$found])[$found->id] ?? null)]);
    }

    /** Deletes a detached volume and its data. */
    public function destroy(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->volumes->delete($this->find($organization, $volume))->load(['region', 'machine', 'storageClass']))]);
    }

    public function attach(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['virtual_machine_id' => ['required', 'uuid']]);
        $found = $this->volumes->attach($this->find($organization, $volume), $request->string('virtual_machine_id')->toString());

        return new JsonResponse(['data' => self::json($found->load(['region', 'machine', 'storageClass']))]);
    }

    public function detach(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->volumes->detach($this->find($organization, $volume))->load(['region', 'machine', 'storageClass']))]);
    }

    /** Changes its billing: now (prorated; unused prepaid time credited) or when its term ends; `paid_monthly` for a year paid monthly. */
    public function billing(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['billing_cycle' => ['required', BillingCycle::rule()], 'paid_monthly' => ['sometimes', 'boolean'], 'timing' => ['sometimes', 'in:now,term_end']]);
        $found = $this->volumes->changeBilling($this->find($organization, $volume), $request->string('billing_cycle')->toString(), $request->boolean('paid_monthly'),
            $request->input('timing') === 'term_end' ? 'term_end' : 'now');

        return new JsonResponse(['data' => self::json($found->load(['region', 'machine', 'storageClass']))]);
    }

    /** Cancels a change of billing scheduled for the end of the term. */
    public function cancelBillingSwitch(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->volumes->cancelBillingSwitch($this->find($organization, $volume))->load(['region', 'machine', 'storageClass']))]);
    }

    /** Grows a volume (boot disk or data) to a larger size; never shrinks. */
    public function resize(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** A custom size (larger than now); or a plan of its storage class (volume_plan_id). */
            'size_gb' => ['required_without:volume_plan_id', 'nullable', 'integer', 'between:1,2000'],
            'volume_plan_id' => ['nullable', 'uuid'],
        ]);

        return new JsonResponse(['data' => self::json($this->volumes->grow($this->find($organization, $volume), $request->filled('size_gb') ? $request->integer('size_gb') : null,
            $request->filled('volume_plan_id') ? $request->string('volume_plan_id')->toString() : null)->load(['region', 'machine', 'storageClass']))]);
    }

    /** A template of the organization's own from a stopped machine's boot disk (docs/IMAGES.md). */
    public function toTemplate(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $data = $request->validate(DiskTemplates::rules());
        $image = app(DiskTemplates::class)->fromBootDisk($organization, $this->find($organization, $volume), $this->user($request), DiskTemplates::input($data));

        return new JsonResponse(['data' => ['object' => 'private_image', 'id' => $image->id, 'name' => $image->name, 'status' => $image->status]], 201);
    }

    /** CloudBill's total for one period of a volume size (hourly: about a month) and, for a prepaid fixed term, whether the wallet covers it. */
    public function estimate(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['size_gb' => ['required', 'integer', 'min:1', 'max:'.Volumes::MAX_GB], 'billing_cycle' => ['sometimes', BillingCycle::rule()], 'region_id' => ['sometimes', 'uuid'], 'storage_class_id' => ['sometimes', 'nullable', 'uuid'], 'paid_monthly' => ['sometimes', 'boolean'], 'coupon' => ['nullable', 'string', 'max:50']]);
        $cycle = BillingCycle::from($request->string('billing_cycle', 'hourly')->toString());
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        // The class asked for in the region (or its first one); without a region: the first class offered anywhere.
        $class = $request->filled('region_id') ? Extra::storageClass($request->input('storage_class_id'), $request->string('region_id')->toString())
            : Extra::query()->where('kind', Extra::VOLUME)->where('is_enabled', true)->when($request->filled('storage_class_id'), fn ($q) => $q->whereKey($request->input('storage_class_id')))->orderBy('sort')->first();
        $price = $profile?->isSetUp() && $class !== null ? $this->volumes->price($profile, $request->integer('size_gb'), $cycle, $class) : null;
        $total = $profile !== null && $price !== null ? $this->ordering->total($profile, [$price]) : null;

        // Yearly, paid monthly: what is charged now is the first instalment.
        $instalments = $cycle->payableMonthly() && $request->boolean('paid_monthly') && $profile?->isSetUp() && $price !== null ? $this->ordering->paidMonthly($profile, [$price]) : null;

        $coupon = app(Coupons::class)->estimatePart($profile, $request->input('coupon'), $price === null ? [] : [$price], $total, $instalments);

        return new JsonResponse(['data' => ['object' => 'volume_estimate', 'billing_cycle' => $cycle->value, 'offered' => $price !== null,
            'coupon' => $coupon['coupon'] ?? null, 'total_after_coupon' => $coupon['total_after_coupon'] ?? null,
            'period' => $cycle->isHourly() ? 'month' : $cycle->unit(), 'hours' => $cycle->isHourly() ? (int) Prices::HOURS_PER_MONTH : null,
            'unit_price' => $price === null ? null : ($this->prices->quote($profile, ['u' => $price->times(1)])['u'] ?? null),
            // Each of the class's sizes (volume plans), as CloudBill prices it: never multiplied here.
            'plan_prices' => $price === null ? (object) [] : (object) $this->prices->quote($profile, VolumePlan::query()->where('storage_class_id', $class->id)
                ->where('is_enabled', true)->get()->mapWithKeys(fn (VolumePlan $p): array => [$p->id => $price->times($p->size_gb)])->all()),
            'total' => $total, 'wallet_covers' => $total === null || $cycle->isHourly() || $profile->payment_model !== 'prepaid' ? null : $this->ordering->covers($profile, $instalments['now'] ?? $total),
            // Yearly, paid monthly (when offered): the first instalment, the year's total and how many.
            'paid_monthly' => app(Commitments::class)->rulesByCycle($class?->offeringCode()),
            'instalments' => $instalments,
            'excludes_tax' => true]]);
    }

    /**
     * @param  array<string, mixed>|null  $price
     * @return array<string, mixed>
     */
    public static function json(Volume $v, ?array $price = null): array
    {
        return [
            'object' => 'volume', 'id' => $v->id, 'name' => $v->name, 'size_gb' => $v->size_gb, 'status' => $v->status->value, 'busy' => $v->status->isBusy(),
            'billing_cycle' => $v->billing_cycle, 'paid_monthly' => $v->paid_monthly,
            'billing_switch' => $v->billing_switch_to === null ? null : ['to' => $v->billing_switch_to, 'paid_monthly' => $v->billing_switch_paid_monthly, 'at' => $v->billing_switch_at?->toIso8601ZuluString()], 'failure_message' => $v->failure_message,
            'region' => ['id' => $v->region->id, 'code' => $v->region->code, 'name' => $v->region->name, 'country_code' => $v->region->country_code],
            'storage_class' => $v->storageClass === null ? null : ['id' => $v->storageClass->id, 'name' => $v->storageClass->name],
            /** Its plan (a fixed size of its class); null: a custom size. */
            'plan' => $v->volume_plan_id === null ? null : ['id' => $v->volume_plan_id, 'name' => (string) VolumePlan::query()->whereKey($v->volume_plan_id)->value('name')],
            'kind' => $v->kind, 'project' => ['id' => $v->project_id, 'name' => $v->project->name], 'virtual_machine' => $v->machine === null ? null : ['id' => $v->machine->id, 'name' => $v->machine->name], 'device' => $v->device(),
            'price' => $price, 'created_at' => $v->created_at->toIso8601ZuluString(), 'ready_at' => $v->ready_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<int, Volume>  $volumes
     * @return array<string, array<string, mixed>>
     */
    private function priced(Organization $organization, array $volumes): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $references = [];
        foreach ($volumes as $v) {
            if ($v->status->isLive() && ($reference = PriceReference::fromArray($v->price_reference)) !== null) {
                $references[$v->id] = $reference;
            }
        }
        try {
            return $profile === null ? [] : $this->prices->quote($profile, $references);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    private function find(Organization $organization, string $id): Volume
    {
        $found = Volume::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);   // a member limited to some projects sees only theirs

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

    /** The project a request works in: the one given (`project_id`, the organization's), else the member's current, else the default. */
    private function project(Request $request, Organization $organization): string
    {
        return app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
    }
}
