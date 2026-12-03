<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of help guides; `ticket_category` suggests its guides for tickets of that category.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string|null $ticket_category
 * @property int $sort
 */
class HelpTopic extends Model
{
    use HasUuids;

    protected $table = 'help_topics';

    protected $guarded = ['id'];

    /** @return HasMany<HelpArticle, $this> */
    public function articles(): HasMany
    {
        return $this->hasMany(HelpArticle::class, 'topic_id');
    }
}
