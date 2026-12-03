<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * One customer email's subject and text (docs/ADMIN_PLAN.md §7.6): the default (EmailCatalog) until staff reword it.
 *
 * @property string $key
 * @property string $subject
 * @property string $body paragraphs separated by blank lines; {{variables}} are replaced
 * @property string $name
 * @property string $category
 * @property string|null $description when it is sent
 * @property bool $is_live false: ready for a feature not built yet
 */
final class EmailTemplate extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_live' => 'boolean'];
    }
}
