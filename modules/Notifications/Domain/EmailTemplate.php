<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * One customer email's subject and text (docs/ADMIN_PLAN.md §7.6): the default (EmailCatalog) until staff reword it.
 *
 * @property string $key
 * @property string|null $subject staff's subject (null: the default)
 * @property string|null $body staff's text as rich-text HTML, or plain text saved before 2026-12-31 (null: the default)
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
