<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of a machine's activity: an action asked for (`requested`) and how it ended (`succeeded` / `failed`).
 *
 * @property string $id
 * @property string $machine_id
 * @property string $action
 * @property string $outcome
 * @property string|null $message
 * @property string|null $user_id
 * @property CarbonImmutable $created_at
 */
class MachineEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Writes a line of the machine's activity; by the signed-in person when there is one ('' or none: the platform, e.g. a job's outcome). */
    public static function record(string $machineId, string $action, string $outcome, ?string $message = null, ?string $userId = null): void
    {
        $user = $userId === '' ? null : ($userId ?? auth()->id());
        self::query()->create(['machine_id' => $machineId, 'action' => $action, 'outcome' => $outcome, 'message' => $message === null ? null : mb_substr($message, 0, 500),
            'user_id' => is_string($user) ? $user : null]);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
