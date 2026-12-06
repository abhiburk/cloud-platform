<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An alert on a machine's metric (docs/MACHINE_ALERTS.md): above `threshold` for `duration_minutes`, it fires.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $machine_id
 * @property 'cpu'|'memory'|'disk'|'network_out' $metric
 * @property string $threshold
 * @property int $duration_minutes
 * @property bool $is_enabled
 * @property 'ok'|'firing' $state
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property-read Machine $machine
 */
final class MachineAlertRule extends Model
{
    use HasUuids;

    /** Metrics an alert can watch: [label, unit]. */
    public const array METRICS = ['cpu' => ['CPU', '%'], 'memory' => ['Memory', '%'], 'disk' => ['Boot disk used', '%'], 'network_out' => ['Outbound traffic', 'Mbps']];

    public const array DURATIONS = [5, 10, 15, 30, 60];

    public const int MAX_PER_MACHINE = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'duration_minutes' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return HasMany<MachineAlertIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(MachineAlertIncident::class, 'rule_id');
    }

    /** "CPU above 90 % for 10 minutes" */
    public function describe(): string
    {
        [$label, $unit] = self::METRICS[$this->metric];

        return "{$label} above {$this->thresholdText()} {$unit} for {$this->duration_minutes} minutes";
    }

    /** "80", "92.5": trailing zeros after the decimal point dropped (never those of a whole number). */
    public function thresholdText(): string
    {
        $value = (string) $this->threshold;

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
