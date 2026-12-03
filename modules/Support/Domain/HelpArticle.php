<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A help guide, written in Markdown by staff; customers see it rendered with raw HTML stripped.
 *
 * @property string $id
 * @property string $topic_id
 * @property string $slug
 * @property string $title
 * @property string $summary
 * @property string $body
 * @property bool $is_published
 * @property int $sort
 * @property CarbonImmutable $updated_at
 * @property-read HelpTopic $topic
 */
class HelpArticle extends Model
{
    use HasUuids;

    protected $table = 'help_articles';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'sort' => 'integer', 'updated_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<HelpTopic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(HelpTopic::class, 'topic_id');
    }

    /** The body as HTML: Markdown only; any HTML in it is stripped and unsafe links (javascript:, data:) dropped. */
    public function html(): string
    {
        return Str::markdown($this->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }
}
