<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * Staff's own subject and text for one customer email (docs/ADMIN_PLAN.md §7.6), used while enabled.
 *
 * @property string $key
 * @property string $subject
 * @property string $body paragraphs separated by blank lines; {{variables}} are replaced
 * @property bool $is_enabled
 */
final class EmailTemplate extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean'];
    }
}
