<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AdminAuditLog;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\PlanCategory;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Domain\Connection;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Domain\QuotaTier;

/**
 * Logs what staff change in the admin (docs/ADMIN_PLAN.md §7.3): products, prices, regions, connections, customers'
 * organizations and quotas, staff. Only changes made by a signed-in staff member; secrets are never written.
 */
final class AdminAudit
{
    /** The models audited, by the name the log shows. */
    public const array SUBJECTS = [
        Size::class => 'Compute plan',
        PlanCategory::class => 'Plan category',
        Extra::class => 'Priced item',
        Image::class => 'OS version',
        OperatingSystem::class => 'Operating system',
        NetworkOffering::class => 'Network type',
        ProductOffering::class => 'Region offering',
        Region::class => 'Region',
        CloudService::class => 'Cloud service',
        CloudServiceCharge::class => 'Cloud service charge',
        Connection::class => 'Connection',
        Organization::class => 'Organization',
        QuotaTier::class => 'Quota tier',
        Staff::class => 'Staff member',
    ];

    /** Never logged, whatever the model. */
    private const array SECRET = ['password', 'remember_token', 'credentials', 'app_authentication_secret', 'app_authentication_recovery_codes', 'api_key', 'api_secret', 'secret'];

    /** Bookkeeping columns not worth a log line. */
    private const array NOISE = ['updated_at', 'created_at', 'last_signed_in_at', 'last_checked_at', 'health', 'status_message'];

    public static function register(): void
    {
        foreach (array_keys(self::SUBJECTS) as $model) {
            if (! class_exists($model)) {
                continue;
            }
            $model::created(static fn (Model $m) => self::log('created', $m));
            $model::updated(static fn (Model $m) => self::log('updated', $m));
            $model::deleted(static fn (Model $m) => self::log('deleted', $m));
        }
    }

    private static function log(string $action, Model $model): void
    {
        $staff = auth('staff')->user();
        if (! $staff instanceof Staff) {
            return;   // the system, a customer or a job: not a staff change
        }
        $changes = [];
        $keys = match ($action) {
            'updated' => array_keys($model->getChanges()),
            default => array_keys($model->getAttributes()),
        };
        foreach ($keys as $key) {
            if (in_array($key, self::NOISE, true) || in_array($key, [$model->getKeyName()], true)) {
                continue;
            }
            $secret = in_array($key, self::SECRET, true) || str_contains($key, 'secret') || str_contains($key, 'password') || str_contains($key, 'token');
            $old = $action === 'created' ? null : $model->getOriginal($key);
            $new = $action === 'deleted' ? null : $model->getAttribute($key);
            $changes[$key] = $secret ? ['(hidden)', '(changed)'] : [self::plain($old), self::plain($new)];
        }
        if ($action === 'updated' && $changes === []) {
            return;
        }
        AdminAuditLog::query()->create(['staff_id' => $staff->id, 'staff_name' => $staff->name, 'action' => $action, 'subject_type' => self::SUBJECTS[$model::class] ?? class_basename($model),
            'subject_id' => (string) $model->getKey(), 'subject_label' => mb_substr(self::label($model), 0, 200), 'changes' => $changes]);
    }

    /** Its name or code as stored (a charge: its service and unit), else its ID. */
    private static function label(Model $model): string
    {
        $a = $model->getAttributes();

        return (string) ($a['name'] ?? $a['code'] ?? (isset($a['service_key']) ? trim($a['service_key'].' '.($a['unit'] ?? '')) : $model->getKey()));
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
            is_scalar($value) || $value === null || is_array($value) => $value,
            default => (string) json_encode($value),
        };
    }
}
