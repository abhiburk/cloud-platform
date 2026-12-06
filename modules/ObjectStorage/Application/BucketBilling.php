<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Application;

use Carbon\CarbonImmutable;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\ObjectStorage\Domain\Bucket;
use Throwable;

/**
 * Storage billing (docs/OBJECT_STORAGE.md): every hour a bucket existed, its size in GB (as last read, decimal, never
 * floats) is a usage event on its `storage.bucket` resource, meter `storage.object.gb_hours` (sum: GB-hours). The
 * resource is registered when the bucket is ready and ended after its last hour, once deleted. Billed only when
 * Cloud services → Object storage prices unit `gb`; otherwise storage is free and nothing is sent.
 */
final readonly class BucketBilling
{
    private const string GB = '1073741824';

    public function __construct(private BillableResources $billing) {}

    /** The priced item for stored data (an Extra measured as "Object storage GB-hours"), or null when free. */
    public static function charge(): ?Extra
    {
        if (! CloudService::query()->where('key', Buckets::SERVICE)->where('is_enabled', true)->exists()) {
            return null;
        }
        $extraId = CloudServiceCharge::query()->where('service_key', Buckets::SERVICE)->where('unit', 'gb')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();

        return $extra?->priceReference()?->meter === null ? null : $extra;
    }

    /** Sends every whole hour not yet billed, up to the hour before `$now`. @return int hours sent */
    public function run(?CarbonImmutable $now = null): int
    {
        $charge = self::charge();
        if ($charge === null) {
            return 0;
        }
        $until = ($now ?? CarbonImmutable::now())->startOfHour();
        $sent = 0;
        $buckets = Bucket::query()->whereNotNull('ready_at')->whereNull('billing_ended_at')->limit(2000)->get();
        foreach ($buckets as $bucket) {
            try {
                $sent += $this->bill($bucket, $charge, $until);
            } catch (Throwable $e) {
                report($e);   // the next run tries again (event ids are deterministic)
            }
        }

        return $sent;
    }

    private function bill(Bucket $bucket, Extra $charge, CarbonImmutable $until): int
    {
        $readyAt = $bucket->ready_at ?? throw new \LogicException('Billed only once ready.');
        if ($bucket->billed_at === null) {
            $profile = BillingProfile::query()->where('organization_id', $bucket->organization_id)->firstOrFail();
            $this->billing->register($profile, 'storage.bucket', $bucket->id, (string) $charge->offeringCode(), "Bucket {$bucket->name}", $readyAt,
                ['bucket' => $bucket->name, 'project_id' => (string) $bucket->project_id]);
            $bucket->forceFill(['billed_at' => now(), 'billed_through' => $readyAt->startOfHour()])->save();
        }
        // Hours the bucket existed in: from the hour it was ready to the hour it was deleted (any part of an hour counts).
        $end = $bucket->deleted_at === null ? $until : min($until, $bucket->deleted_at->startOfHour()->addHour());
        $gb = bcdiv((string) $bucket->size_bytes, self::GB, 6);
        $hour = $bucket->billed_through ?? $readyAt->startOfHour();
        $sent = 0;
        for (; $hour < $end; $hour = $hour->addHour()) {
            if (bccomp($gb, '0', 6) > 0) {   // an empty bucket costs nothing
                $this->billing->usage("bucket:{$bucket->id}:{$hour->format('YmdH')}", (string) $charge->priceReference()?->meter, rtrim(rtrim($gb, '0'), '.'),
                    $hour->addHour()->subSecond(), 'storage.bucket', $bucket->id);
                $sent++;
            }
            $bucket->forceFill(['billed_through' => $hour->addHour()])->save();
        }
        if ($bucket->deleted_at !== null && ($bucket->billed_through ?? $hour) >= $end) {
            $this->billing->terminate('storage.bucket', $bucket->id, $bucket->deleted_at);
            $bucket->forceFill(['billing_ended_at' => now()])->save();
        }

        return $sent;
    }
}
