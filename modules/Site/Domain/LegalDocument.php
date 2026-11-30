<?php

declare(strict_types=1);

namespace Modules\Site\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One version of a legal document: written here (sanitised HTML) or hosted elsewhere (external URL). Once published,
 * a version never changes; a change is a new version. `requires_acceptance` asks existing users to accept it at their
 * next sign-in.
 *
 * @property string $id
 * @property LegalKind $kind
 * @property string $title
 * @property string $version
 * @property string|null $content
 * @property string|null $external_url
 * @property CarbonImmutable $effective_at
 * @property CarbonImmutable|null $published_at
 * @property bool $requires_acceptance
 */
class LegalDocument extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kind' => LegalKind::class, 'effective_at' => 'immutable_datetime', 'published_at' => 'immutable_datetime', 'requires_acceptance' => 'boolean'];
    }

    /** The version in force for each kind: the newest published one already effective. */
    public static function current(LegalKind $kind): ?self
    {
        return self::query()->where('kind', $kind)->whereNotNull('published_at')->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')->orderByDesc('published_at')->orderByDesc('version')->first();
    }

    /** @return array<string, self> kind => document, for every kind that has one in force */
    public static function allCurrent(): array
    {
        $current = [];
        foreach (LegalKind::cases() as $kind) {
            if (($document = self::current($kind)) !== null) {
                $current[$kind->value] = $document;
            }
        }

        return $current;
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /** Safe to show in the portal: staff-written HTML, cleaned of scripts and anything else unsafe. */
    public function safeContent(): ?string
    {
        return $this->content === null ? null : Str::sanitizeHtml($this->content);
    }

    /** @param  Builder<self>  $query */
    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }
}
