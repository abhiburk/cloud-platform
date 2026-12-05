<?php

declare(strict_types=1);

namespace Modules\Site\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The operator's branding: name, logo, the sign-in panel's words, support contacts and company details. Separate from
 * the theme (the look): one theme can carry any operator's words.
 *
 * @property string $id
 * @property bool $is_default
 * @property string $name
 * @property string $theme
 * @property string $default_country
 * @property string $account_number_prefix
 * @property string|null $logo_path
 * @property string|null $favicon_path
 * @property string|null $logo_dark_path a logo for dark backgrounds (dark mode, the admin's dark theme)
 * @property string|null $website_url
 * @property string|null $status_page_url
 * @property string $headline
 * @property string|null $pitch
 * @property list<string> $highlights
 * @property string|null $footer_line
 * @property string|null $support_email
 * @property string|null $support_phone
 * @property string|null $company_legal_name
 * @property string|null $company_address
 */
class Brand extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'highlights' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->where('is_default', true)->firstOrFail();
    }
}
