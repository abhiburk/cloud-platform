<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * Staff's translation of an email into another language (docs/PORTAL_IMPROVEMENTS.md §3); English lives in
 * EmailTemplate. People whose language has none get English.
 *
 * @property string $key
 * @property string $locale
 * @property string $subject
 * @property string $body rich-text HTML
 */
final class EmailTemplateTranslation extends Model
{
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $guarded = [];
}
